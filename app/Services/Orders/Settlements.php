<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\CashHandover;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Money\CashHandovers;
use App\Support\BnDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F28: cash on delivery. Shahidars collect, hand the cash to Dawat; Dawat pays
 * each cook for every box she cooked (delivered, or cooked but not received),
 * less the commission. payment_method on orders leaves room for bKash later.
 */
class Settlements
{
    /** Boxes a cook gets paid for: cooked and handed to the shahidar. */
    private const COOKED = [OrderStatus::Delivered, OrderStatus::Failed];

    public function markPaid(Order $order, User $collector): Order
    {
        return DB::transaction(function () use ($order, $collector) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== OrderStatus::Delivered) {
                throw ValidationException::withMessages(['order' => 'আগে খাবার পৌঁছানো চিহ্নিত করুন।']);
            }
            if ($order->customer?->paysByBill()) {
                throw ValidationException::withMessages(['order' => 'এই গ্রাহক বিলে টাকা দেন; এলাকা ম্যানেজার টাকা নেবেন না।']);
            }
            if ($order->paid_at === null) {
                $order->forceFill(['paid_at' => now(), 'collected_by' => $collector->id, 'payment_method' => 'cash'])->save();
            }

            return $order;
        });
    }

    /**
     * F56: Dawat's fee and the delivery share are fixed on each box (CookFees).
     *
     * @return Collection<int, array{kitchen: Kitchen, orders: int, gross: int, commission: int, delivery: int, payable: int, from: ?string, to: ?string}>
     */
    public function cooksDue(): Collection
    {
        // Self-pickup boxes were paid to the cook directly (F29).
        $rows = Order::whereIn('status', self::COOKED)->whereNull('cook_settlement_id')->where('payment_method', '!=', 'cash_to_cook')
            ->selectRaw('kitchen_id, COUNT(*) AS n, SUM(food_paisa) AS gross, SUM(platform_fee_paisa) AS fee, SUM(cook_delivery_paisa) AS cut, SUM(box_cook_paisa) AS box, MIN(service_date) AS d0, MAX(service_date) AS d1')
            ->groupBy('kitchen_id')->get();
        // F222: open adjustments (a box changed after she was paid) count too
        $adj = MoneyAdjustment::open()->where('party', 'kitchen')->selectRaw('party_id, SUM(amount_paisa) AS amt')->groupBy('party_id')->pluck('amt', 'party_id');
        foreach ($adj->keys()->diff($rows->pluck('kitchen_id')) as $kid) {
            $rows->push((object) ['kitchen_id' => $kid, 'n' => 0, 'gross' => 0, 'fee' => 0, 'cut' => 0, 'box' => 0, 'd0' => '', 'd1' => '']);
        }
        $kitchens = Kitchen::whereIn('id', $rows->pluck('kitchen_id'))->with('user')->get()->keyBy('id');

        return $rows->filter(fn ($r) => isset($kitchens[$r->kitchen_id]))->map(function ($r) use ($kitchens, $adj) {
            $gross = (int) $r->gross;
            $commission = (int) $r->fee;
            $delivery = (int) $r->cut;

            return [
                'kitchen' => $kitchens[$r->kitchen_id],
                'orders' => (int) $r->n,
                'gross' => $gross,
                'commission' => $commission,
                'delivery' => $delivery,
                'box' => (int) $r->box,
                'adjust' => (int) ($adj[$r->kitchen_id] ?? 0),
                'payable' => $gross - $commission - $delivery - (int) $r->box + (int) ($adj[$r->kitchen_id] ?? 0),
                'from' => (string) $r->d0,
                'to' => (string) $r->d1,
            ];
        })->sortByDesc('payable')->values();
    }

    /**
     * Cash each area manager holds for Dawat: what he collected, less what he
     * paid cooks at their door from it (F110). Can be below zero: Dawat owes him.
     *
     * @return Collection<int, array{shahidar: User, orders: int, collected: int, paid_cooks: int, cash: int}>
     */
    public function shahidarCash(): Collection
    {
        // F186: a box's cash is with the rider until the Operation Head says she got it, then with her.
        $orders = Order::whereNotNull('paid_at')->where('payment_method', 'cash')->whereNull('shahidar_settlement_id')
            ->with('handover')->get(['id', 'collected_by', 'handover_id', 'food_paisa', 'delivery_fee_paisa', 'receiver_paisa', 'offer_paisa']);
        $rows = $orders->groupBy(fn (Order $o) => CashHandovers::holderOf($o));
        $paid = $this->cookPayoutsQuery()->selectRaw('cash_from_shahidar_id, SUM(amount_paisa) AS paid')
            ->groupBy('cash_from_shahidar_id')->pluck('paid', 'cash_from_shahidar_id');
        $ids = $rows->keys()->merge($paid->keys())->filter()->unique();
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        $toDawat = CashHandover::whereNull('to_user_id')->whereNull('confirmed_at')->whereNull('rejected_at')->get()->groupBy('from_user_id');
        $sent = CashHandover::whereNotNull('to_user_id')->whereNull('confirmed_at')->whereNull('rejected_at')->get()->groupBy('from_user_id');

        return $ids->filter(fn ($id) => isset($users[$id]))
            ->map(function ($id) use ($rows, $paid, $users, $toDawat, $sent) {
                $cash = (int) ($rows[$id] ?? collect())->sum(fn (Order $o) => $o->totalPaisa());

                return [
                    'shahidar' => $users[$id],
                    'orders' => ($rows[$id] ?? collect())->count(),
                    'collected' => $cash,
                    'paid_cooks' => (int) ($paid[$id] ?? 0),
                    'cash' => $cash - (int) ($paid[$id] ?? 0),
                    'is_head' => $users[$id]->hasRole(CashHandovers::HEAD_ROLE),
                    // F186: "দাওয়াতকে দিলাম" said and not yet confirmed here; given to the Operation Head, not yet confirmed by her
                    'said_given_paisa' => (int) ($toDawat[$id] ?? collect())->sum('amount_paisa'),
                    'sent_to_head_paisa' => (int) ($sent[$id] ?? collect())->sum('amount_paisa'),
                ];
            })
            ->sortByDesc('cash')->values();
    }

    /** F110: cooks paid at the door from an area manager's cash, not yet set against his hand-over. */
    private function cookPayoutsQuery()
    {
        return Settlement::where('kind', 'cook')->whereNotNull('cash_from_shahidar_id')->whereNull('offset_settlement_id');
    }

    /** F110: what this cook is owed now (the same sum "পরিশোধ" would pay). */
    public function dueFor(Kitchen $kitchen): array
    {
        $orders = Order::where('kitchen_id', $kitchen->id)->whereIn('status', self::COOKED)
            ->whereNull('cook_settlement_id')->where('payment_method', '!=', 'cash_to_cook')->get();

        return [
            'orders' => $orders->count(),
            'payable' => (int) $orders->sum('food_paisa') - (int) $orders->sum('platform_fee_paisa') - (int) $orders->sum('cook_delivery_paisa') - (int) $orders->sum('box_cook_paisa'),
            'from' => $orders->min('service_date')?->toDateString(),
            'to' => $orders->max('service_date')?->toDateString(),
        ];
    }

    /** Customers who got food (or were out) and have not paid yet. */
    public function customersOwing(): Collection
    {
        return Order::where(fn ($q) => $q->where('status', OrderStatus::Failed)
            ->orWhere(fn ($q) => $q->where('status', OrderStatus::Delivered)->whereNull('paid_at')))
            ->whereNull('paid_at')
            // F39: boxes on a bill are followed up on the bill.
            ->whereNull('bill_id')
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhereHas('customer', fn ($c) => $c->where('billing', 'each')))
            ->where('payment_method', '!=', 'cash_to_cook')
            ->with(['customer.user', 'buyer', 'shahidar'])
            ->orderBy('service_date')
            ->get();
    }

    public function cashHeldBy(User $shahidar): int
    {
        return CashHandovers::held($shahidar) - (int) $this->cookPayoutsQuery()->where('cash_from_shahidar_id', $shahidar->id)->sum('amount_paisa');
    }

    /** @param  User|null  $fromCashOf  F110: an area manager paid her at the door from the cash he holds */
    /**
     * @param  User|null  $fromCashOf  F110: an area manager paid her at the door from the cash he holds
     * @param  list<int>|null  $onlyOrderIds  F222: just these boxes (the money control page)
     */
    public function payCook(Kitchen $kitchen, User $by, ?string $note = null, ?User $fromCashOf = null, ?array $onlyOrderIds = null): Settlement
    {
        return DB::transaction(function () use ($kitchen, $by, $note, $fromCashOf, $onlyOrderIds) {
            $orders = Order::where('kitchen_id', $kitchen->id)->whereIn('status', self::COOKED)
                ->whereNull('cook_settlement_id')->where('payment_method', '!=', 'cash_to_cook')
                ->when($onlyOrderIds !== null, fn ($q) => $q->whereIn('id', $onlyOrderIds))->lockForUpdate()->get();
            // F222: differences left from boxes changed after she was paid come with this payout
            $adjust = MoneyAdjustment::open()->where('party', 'kitchen')->where('party_id', $kitchen->id)->lockForUpdate()->get();
            if ($orders->isEmpty() && $adjust->isEmpty()) {
                throw ValidationException::withMessages(['kitchen' => 'এই গৃহিণীর পাওনা কিছু নেই।']);
            }
            $gross = (int) $orders->sum('food_paisa');
            $commission = (int) $orders->sum('platform_fee_paisa');
            $delivery = (int) $orders->sum('cook_delivery_paisa');
            $box = (int) $orders->sum('box_cook_paisa'); // F215

            $settlement = Settlement::create([
                'kind' => 'cook',
                'kitchen_id' => $kitchen->id,
                'orders_count' => $orders->count(),
                'gross_paisa' => $gross,
                'commission_paisa' => $commission,
                'delivery_paisa' => $delivery,
                'box_paisa' => $box,
                'amount_paisa' => $gross - $commission - $delivery - $box + (int) $adjust->sum('amount_paisa'),
                'from_date' => $orders->min('service_date') ?? now('Asia/Dhaka')->toDateString(),
                'to_date' => $orders->max('service_date') ?? now('Asia/Dhaka')->toDateString(),
                'note' => $adjust->isNotEmpty() ? mb_substr(trim(($note ? $note.' · ' : '').'সমন্বয় '.BnDate::taka((int) $adjust->sum('amount_paisa'))), 0, 200) : $note,
                'settled_by' => $by->id,
                'cash_from_shahidar_id' => $fromCashOf?->id,
            ]);
            Order::whereIn('id', $orders->pluck('id'))->update(['cook_settlement_id' => $settlement->id]);
            MoneyAdjustment::whereIn('id', $adjust->pluck('id'))->update(['settlement_id' => $settlement->id, 'settled_at' => now()]);

            return $settlement;
        });
    }

    public function receiveFromShahidar(User $shahidar, User $by, ?string $note = null): Settlement
    {
        return DB::transaction(function () use ($shahidar, $by, $note) {
            // F186: what he holds — a rider's own cash, or what riders gave this Operation Head.
            $orders = CashHandovers::heldQuery($shahidar)->lockForUpdate()->get();
            // F110: what he paid cooks from this cash comes off what he hands over.
            $payouts = $this->cookPayoutsQuery()->where('cash_from_shahidar_id', $shahidar->id)->lockForUpdate()->get();
            if ($orders->isEmpty() && $payouts->isEmpty()) {
                throw ValidationException::withMessages(['shahidar' => 'এই এলাকা ম্যানেজারের কাছে জমা টাকা নেই।']);
            }
            $cash = (int) $orders->sum(fn (Order $o) => $o->totalPaisa());
            $paid = (int) $payouts->sum('amount_paisa');
            $net = $cash - $paid;
            if ($net < 0) {
                $note = trim(($note ? $note.' · ' : '').'দাওয়াত এলাকা ম্যানেজারকে '.BnDate::taka(-$net).' ফেরত দেবে');
            }

            $settlement = Settlement::create([
                'kind' => 'shahidar',
                'shahidar_id' => $shahidar->id,
                'orders_count' => $orders->count(),
                'gross_paisa' => $cash,
                'cook_paid_paisa' => $paid,
                'amount_paisa' => max(0, $net),
                'from_date' => $orders->min('service_date') ?? $payouts->min('from_date'),
                'to_date' => $orders->max('service_date') ?? $payouts->max('to_date'),
                'note' => $note ? mb_substr($note, 0, 200) : null,
                'settled_by' => $by->id,
            ]);
            Order::whereIn('id', $orders->pluck('id'))->update(['shahidar_settlement_id' => $settlement->id]);
            // F186: a rider's hand-over still waiting for the Operation Head is settled by Dawat now; her "দাওয়াতকে দিলাম" is done.
            CashHandover::whereIn('id', $orders->pluck('handover_id')->filter()->unique())->whereNull('confirmed_at')
                ->update(['confirmed_at' => now(), 'confirmed_by' => $by->id]);
            CashHandover::where('from_user_id', $shahidar->id)->whereNull('to_user_id')->whereNull('confirmed_at')->whereNull('rejected_at')
                ->update(['confirmed_at' => now(), 'confirmed_by' => $by->id]);
            Settlement::whereIn('id', $payouts->pluck('id'))->update(['offset_settlement_id' => $settlement->id]);

            return $settlement;
        });
    }
}
