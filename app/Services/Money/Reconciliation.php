<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\Bill;
use App\Models\CashEntry;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Support\BnDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * F221 (owner, 18 Dec): "হিসাব মেলানো" — for any run of days: what each customer owes and paid,
 * what each cook earned and got, what each rider took and handed over, Dawat's cash box, Dawat's
 * profit, and every place the money does not add up.
 */
final class Reconciliation
{
    private const TZ = 'Asia/Dhaka';

    /** @return array<string, mixed> */
    public function period(string $from, string $to): array
    {
        $boxes = Order::whereBetween('service_date', [$from, $to])
            ->whereIn('status', [OrderStatus::Delivered, OrderStatus::Failed])
            ->with(['customer.user', 'kitchen.user', 'shahidar', 'buyer'])->orderBy('service_date')->orderBy('seq')->get();

        $customers = $this->customers($boxes);
        $cooks = $this->cooks($boxes);
        $riders = $this->riders($boxes, $from, $to);
        $cash = app(DawatCash::class)->summary($from, $to);
        $profit = $this->profit($boxes, $from, $to);
        $mismatches = $this->mismatches($boxes, $riders, $cash, $from, $to);

        return compact('from', 'to', 'boxes', 'customers', 'cooks', 'riders', 'cash', 'profit', 'mismatches') + [
            'totals' => [
                'boxes' => $boxes->count(),
                'plates' => (int) $boxes->sum('plates'),
                'customers_owe' => (int) $customers->sum('amount'),
                'customers_paid' => (int) $customers->sum('paid'),
                'cooks_earned' => (int) $cooks->sum('earned'),
                'cooks_paid' => (int) $cooks->sum('paid'),
                'riders_cash' => (int) $riders->sum('collected'),
                'riders_held' => (int) $riders->sum('held'),
                'profit' => $profit['net'],
                'mismatches' => $mismatches->count(),
            ],
        ];
    }

    /** One box's money, line by line (the Excel's "বক্স" sheet). @return array<string, int|string> */
    public static function boxRow(Order $o): array
    {
        $earned = (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa;

        return [
            'date' => $o->service_date->toDateString(),
            'code' => $o->code(),
            'meal' => $o->meal_slot->label(),
            'customer' => $o->recipient()?->name ?: 'গ্রাহক',
            'cook' => $o->kitchen?->display_name ?? '—',
            'rider' => $o->shahidar?->name ?? '—',
            'plates' => (int) $o->plates,
            'status' => $o->status->label(),
            'customer_pays' => $o->totalPaisa(),
            'food' => (int) $o->food_paisa,
            'delivery' => (int) $o->delivery_fee_paisa,
            'box_customer' => (int) $o->box_customer_paisa,
            'offer' => $o->offerOffPaisa(),
            'receiver' => (int) $o->receiver_paisa,
            'cook_gets' => $earned,
            'dawat_fee' => (int) $o->platform_fee_paisa,
            'cook_offer' => (int) $o->cook_offer_paisa,
            'cook_delivery' => (int) $o->cook_delivery_paisa,
            'box_cook' => (int) $o->box_cook_paisa,
            'rider_pay' => (int) $o->shahidar_fee_paisa,
            'ops_pay' => (int) $o->ops_head_fee_paisa,
            'dawat_keeps' => $o->totalPaisa() - $earned - (int) $o->shahidar_fee_paisa - (int) $o->ops_head_fee_paisa - (int) $o->box_customer_paisa - (int) $o->box_cook_paisa,
            'paid' => $o->paid_at ? 'হ্যাঁ' : ($o->bill_id ? 'বিলে' : 'না'),
            'cook_paid' => $o->cook_settlement_id ? 'হ্যাঁ' : 'না',
        ];
    }

    private function customers(Collection $boxes): Collection
    {
        return $boxes->where('payment_method', '!=', 'cash_to_cook')->groupBy(fn (Order $o) => $o->customer_id ? 'c'.$o->customer_id : 'b'.$o->buyer_id)
            ->map(function (Collection $g) {
                $o = $g->first();
                $c = $o->customer;

                return [
                    'name' => $o->recipient()?->name ?: 'গ্রাহক',
                    'phone' => $o->recipient()?->phone,
                    'billing' => $c ? (Customer::BILLING_LABELS[$c->billing] ?? '') : 'একবারের',
                    'boxes' => $g->count(),
                    'amount' => (int) $g->sum(fn (Order $x) => $x->totalPaisa()),
                    'offer' => (int) $g->sum(fn (Order $x) => $x->offerOffPaisa()),
                    'paid' => (int) $g->whereNotNull('paid_at')->sum(fn (Order $x) => $x->totalPaisa()),
                    'on_bill' => (int) $g->whereNull('paid_at')->whereNotNull('bill_id')->sum(fn (Order $x) => $x->totalPaisa()),
                ];
            })->map(fn (array $r) => $r + ['due' => $r['amount'] - $r['paid']])->sortByDesc('due')->values();
    }

    private function cooks(Collection $boxes): Collection
    {
        return $boxes->where('payment_method', '!=', 'cash_to_cook')->groupBy('kitchen_id')->map(function (Collection $g) {
            /** @var Kitchen $k */
            $k = $g->first()->kitchen;
            $earned = fn (Order $o) => (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa;

            return [
                'name' => $k?->display_name ?? '—',
                'phone' => $k?->user?->phone,
                'pay' => $k?->payLabel(),
                'next' => $k ? BnDate::day($k->nextPayDay()) : '',
                'boxes' => $g->count(),
                'food' => (int) $g->sum('food_paisa'),
                'fee' => (int) $g->sum('platform_fee_paisa'),
                'cook_offer' => (int) $g->sum('cook_offer_paisa'),
                'delivery' => (int) $g->sum('cook_delivery_paisa'),
                'box' => (int) $g->sum('box_cook_paisa'),
                'earned' => (int) $g->sum($earned),
                'paid' => (int) $g->whereNotNull('cook_settlement_id')->sum($earned),
            ];
        })->map(fn (array $r) => $r + ['due' => $r['earned'] - $r['paid']])->sortByDesc('due')->values();
    }

    private function riders(Collection $boxes, string $from, string $to): Collection
    {
        [$a, $b] = [Carbon::parse($from, self::TZ)->startOfDay()->utc(), Carbon::parse($to, self::TZ)->endOfDay()->utc()];
        $ids = $boxes->pluck('shahidar_id')->filter()->merge(Order::whereBetween('paid_at', [$a, $b])->where('payment_method', 'cash')->pluck('collected_by'))->filter()->unique();

        return User::whereIn('id', $ids)->get()->map(function (User $u) use ($boxes, $a, $b) {
            $collected = (int) Order::where('collected_by', $u->id)->where('payment_method', 'cash')->whereBetween('paid_at', [$a, $b])->get()->sum(fn (Order $o) => $o->totalPaisa());
            $handed = (int) Settlement::where('kind', 'shahidar')->where('shahidar_id', $u->id)->whereBetween('created_at', [$a, $b])->sum('amount_paisa');
            $mine = $boxes->where('shahidar_id', $u->id);

            return [
                'name' => $u->name,
                'phone' => $u->phone,
                'boxes' => $mine->count(),
                'collected' => $collected,
                'handed' => $handed,
                'held' => CashHandovers::held($u),
                'pay_earned' => (int) $mine->sum('shahidar_fee_paisa'),
                'pay_paid' => (int) $mine->whereNotNull('shahidar_pay_settlement_id')->sum('shahidar_fee_paisa'),
            ];
        })->sortByDesc('held')->values();
    }

    /** Dawat's profit on the boxes of the period, and the cash view beside it. @return array<string, int> */
    private function profit(Collection $boxes, string $from, string $to): array
    {
        $sum = fn (string $f) => (int) $boxes->sum($f);
        $customers = (int) $boxes->sum(fn (Order $o) => $o->totalPaisa());
        $cooks = (int) $boxes->sum(fn (Order $o) => (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa);
        $boxCost = $sum('box_customer_paisa') + $sum('box_cook_paisa');
        $expenses = (int) CashEntry::where('kind', 'expense')->whereBetween('on', [$from, $to])->sum('amount_paisa');
        $gross = $customers - $cooks - $sum('shahidar_fee_paisa') - $sum('ops_head_fee_paisa') - $boxCost;

        return [
            'customers' => $customers,
            'cooks' => $cooks,
            'dawat_fee' => $sum('platform_fee_paisa'),
            'delivery_in' => $sum('delivery_fee_paisa') + $sum('cook_delivery_paisa'),
            'box_in' => $boxCost,
            'offers' => (int) $boxes->sum(fn (Order $o) => $o->offerOffPaisa()) + $sum('cook_offer_paisa'),
            'receiver' => -$sum('receiver_paisa'),
            'rider_pay' => $sum('shahidar_fee_paisa'),
            'ops_pay' => $sum('ops_head_fee_paisa'),
            'box_cost' => $boxCost,
            'gross' => $gross,
            'expenses' => $expenses,
            'net' => $gross - $expenses,
        ];
    }

    /** @return Collection<int, array{what: string, detail: string}> */
    private function mismatches(Collection $boxes, Collection $riders, array $cash, string $from, string $to): Collection
    {
        $out = collect();
        $today = now(self::TZ)->toDateString();
        // 1. a delivered cash box nobody wrote the money for (before today)
        foreach ($boxes as $o) {
            if ($o->status === OrderStatus::Delivered && ! $o->paid_at && ! $o->bill_id && $o->payment_method === 'cash'
                && ! $o->customer?->paysByBill() && $o->service_date->toDateString() < $today) {
                $out->push(['what' => 'টাকা নেওয়া লেখা হয়নি', 'detail' => 'বক্স '.$o->code().' · '.($o->recipient()?->name ?: 'গ্রাহক').' · '.BnDate::taka($o->totalPaisa()).' · '.($o->shahidar?->name ?? '')]);
            }
        }
        // 2. cash still with a rider
        foreach ($riders as $r) {
            if ($r['held'] > 0) {
                $out->push(['what' => 'রাইডারের হাতে টাকা রয়ে গেছে', 'detail' => $r['name'].' · '.BnDate::taka($r['held'])]);
            }
        }
        // 3. a bill whose total is not its boxes
        Bill::whereIn('status', ['open', 'partial', 'paid'])->whereBetween('period_to', [$from, $to])->with('orders')->get()
            ->each(function (Bill $b) use ($out) {
                $sum = (int) $b->orders->sum(fn (Order $o) => $o->totalPaisa());
                if ($sum !== (int) $b->total_paisa) {
                    $out->push(['what' => 'বিলের মোট আর বক্সের যোগফল মেলে না', 'detail' => 'বিল '.$b->number.' · বিলে '.BnDate::taka((int) $b->total_paisa).', বক্সে '.BnDate::taka($sum)]);
                }
            });
        // 4. a cook says she did not get a payout; or her money day passed and she is still owed
        Settlement::where('kind', 'cook')->whereNotNull('cook_disputed_at')->whereNull('cook_confirmed_at')->with('kitchen')->get()
            ->each(fn (Settlement $s) => $out->push(['what' => 'গৃহিণী বলছেন টাকা পাননি', 'detail' => ($s->kitchen?->display_name ?? '').' · '.BnDate::taka((int) $s->amount_paisa)]));
        // 5. a count of the cash in hand off the book
        foreach ($cash['counts'] as $c) {
            if ($c['diff'] !== 0) {
                $out->push(['what' => 'ক্যাশবাক্স গুনে মেলেনি', 'detail' => BnDate::day($c['on']).' · '.($c['diff'] < 0 ? 'কম ' : 'বেশি ').BnDate::taka(abs($c['diff']))]);
            }
        }

        return $out->values();
    }
}
