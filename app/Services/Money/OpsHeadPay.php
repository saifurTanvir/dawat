<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Support\BnDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F184 (owner, 11 Dec): the Operation Head earns a share of the delivery charge of each box
 * delivered on a trip she gave a delivery man (default 5%). Where it comes from is the
 * admin's choice: the rider's fare (default), Dawat's own income, or added to the
 * customer's delivery charge. Stamped on the box as it is delivered, so a later change
 * of the rule leaves old boxes alone; Dawat pays her (Settlement kind ops_head_pay).
 */
class OpsHeadPay
{
    public const KEY = 'ops_head_pay';

    public const SOURCES = [
        'rider' => 'রাইডারের ভাড়া থেকে কাটা যাবে',
        'dawat' => 'দাওয়াত নিজের আয় থেকে দেবে',
        'customer' => 'কাস্টমারের ডেলিভারি চার্জে যোগ হবে',
    ];

    /** @return array{pct_bp: int, source: string} percent in basis points (500 = 5%) */
    public static function rule(): array
    {
        $s = AppSetting::get(self::KEY, ['pct_bp' => 500, 'source' => 'rider']);
        $source = array_key_exists($s['source'] ?? '', self::SOURCES) ? $s['source'] : 'rider';

        return ['pct_bp' => max(0, min(10000, (int) ($s['pct_bp'] ?? 500))), 'source' => $source];
    }

    public static function text(): string
    {
        $r = self::rule();

        return 'ডেলিভারি চার্জের '.Order::banglaDigits(rtrim(rtrim(number_format($r['pct_bp'] / 100, 2, '.', ''), '0'), '.')).'% — '.self::SOURCES[$r['source']];
    }

    /**
     * Called as a box is saved delivered (Order::booted), around the area manager's own stamp:
     * her share is worked out on the delivery charge as it stands, then taken from the rider,
     * left to Dawat, or added to the customer's charge.
     */
    public static function stamp(Order $order, callable $stampRider): void
    {
        if (! $order->ops_head_id || $order->ops_head_fee_paisa !== null) {
            $stampRider($order);

            return;
        }
        $r = self::rule();
        $fee = intdiv(max(0, (int) $order->delivery_fee_paisa) * $r['pct_bp'], 10000);
        $order->ops_head_fee_paisa = $fee;
        $stampRider($order); // the rider's share of the charge before any change

        if ($fee <= 0) {
            return;
        }
        if ($r['source'] === 'rider' && $order->shahidar_fee_paisa !== null) {
            $order->shahidar_fee_paisa = max(0, (int) $order->shahidar_fee_paisa - $fee);
        } elseif ($r['source'] === 'customer' && $order->paid_at === null && $order->bill_id === null) {
            $order->delivery_fee_paisa = (int) $order->delivery_fee_paisa + $fee;
        }
        // 'dawat', or a box already paid for: Dawat pays it from its income.
    }

    /** What an Operation Head is owed and has been paid. */
    public function income(User $head): array
    {
        $boxes = Order::where('ops_head_id', $head->id)->where('status', OrderStatus::Delivered)->where('ops_head_fee_paisa', '>', 0)
            ->with(['customer.user', 'buyer', 'kitchen', 'officeDrop.company'])->orderByDesc('service_date')->orderBy('meal_slot')->get();
        [$due, $paid] = $boxes->partition(fn (Order $o) => $o->ops_head_pay_settlement_id === null);
        $today = now('Asia/Dhaka')->toDateString();
        $weekFrom = now('Asia/Dhaka')->subDays(6)->toDateString();
        $monthFrom = now('Asia/Dhaka')->startOfMonth()->toDateString();
        $sumFrom = fn (string $from) => (int) $boxes->filter(fn (Order $o) => $o->service_date->toDateString() >= $from)->sum('ops_head_fee_paisa');

        return [
            'rule' => self::text(),
            'today_paisa' => $sumFrom($today),
            'week_paisa' => $sumFrom($weekFrom),
            'month_paisa' => $sumFrom($monthFrom),
            'due_paisa' => (int) $due->sum('ops_head_fee_paisa'),
            'paid_paisa' => (int) $paid->sum('ops_head_fee_paisa'),
            'days' => $due->groupBy(fn (Order $o) => $o->service_date->toDateString())->map(fn (Collection $rows, string $date) => [
                'date' => $date,
                'label' => BnDate::day($date),
                'total_paisa' => (int) $rows->sum('ops_head_fee_paisa'),
                'rows' => $rows->map(fn (Order $o) => [
                    'what' => $o->officeDrop?->company ? $o->officeDrop->company->name.' · ট্রিপ '.Order::banglaDigits((string) $o->officeDrop->trip) : ($o->recipient()?->name ?: 'বাসার বক্স'),
                    'meal' => $o->meal_slot->label(),
                    'delivery_paisa' => (int) $o->delivery_fee_paisa,
                    'amount_paisa' => (int) $o->ops_head_fee_paisa,
                ])->values()->all(),
            ])->sortByDesc('date')->values()->all(),
        ];
    }

    /** The admin pays her everything she is owed. */
    public function pay(User $head, User $by, ?string $note = null): Settlement
    {
        return DB::transaction(function () use ($head, $by, $note) {
            $orders = Order::where('ops_head_id', $head->id)->where('status', OrderStatus::Delivered)
                ->where('ops_head_fee_paisa', '>', 0)->whereNull('ops_head_pay_settlement_id')->lockForUpdate()->get();
            if ($orders->isEmpty()) {
                throw ValidationException::withMessages(['head' => 'ওনার পাওনা নেই।']);
            }
            $amount = (int) $orders->sum('ops_head_fee_paisa');
            $s = Settlement::create([
                'kind' => 'ops_head_pay',
                'shahidar_id' => $head->id, // the payee
                'orders_count' => $orders->count(),
                'gross_paisa' => $amount,
                'amount_paisa' => $amount,
                'from_date' => $orders->min('service_date'),
                'to_date' => $orders->max('service_date'),
                'note' => $note ? mb_substr($note, 0, 200) : null,
                'settled_by' => $by->id,
            ]);
            Order::whereIn('id', $orders->pluck('id'))->update(['ops_head_pay_settlement_id' => $s->id]);

            return $s;
        });
    }

    /** @return Collection<int, object{ops_head_id: int, owed: int, n: int}> */
    public static function owed(): Collection
    {
        return Order::where('status', OrderStatus::Delivered)->where('ops_head_fee_paisa', '>', 0)->whereNull('ops_head_pay_settlement_id')
            ->whereNotNull('ops_head_id')->selectRaw('ops_head_id, SUM(ops_head_fee_paisa) AS owed, COUNT(*) AS n')
            ->groupBy('ops_head_id')->get()->keyBy('ops_head_id');
    }
}
