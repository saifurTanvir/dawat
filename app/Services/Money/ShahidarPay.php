<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Support\BnDate;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner, 3 Dec: what an area manager earns. Each box he delivers earns him a
 * share of the customer's delivery charge (default all of it), or a fixed
 * amount per plate — set by the admin. It is stamped on the box when it is
 * delivered, so a later change of the rule doesn't change old boxes. Dawat
 * pays him (Settlement kind shahidar_pay); his "আমার আয়" page shows what he is
 * owed and what he got, with the detail by day and customer.
 */
class ShahidarPay
{
    public const KEY = 'shahidar_pay';

    /** F259 (owner, 30 Dec): a monthly salary is the default — then a box earns him nothing on its own and "আমার আয়" is hidden. */
    public const TYPES = ['salary' => 'মাসিক বেতন', 'percent' => 'প্রতি পার্সেলে: ডেলিভারি চার্জের ভাগ (%)', 'fixed' => 'প্রতি পার্সেলে: প্রতি প্লেট নির্দিষ্ট টাকা'];

    /** @return array{type: string, value: int} percent in basis points, fixed in paisa per plate, salary 0 */
    public static function rule(): array
    {
        $s = AppSetting::get(self::KEY, ['type' => 'salary', 'value' => 0]);
        $type = in_array($s['type'] ?? null, array_keys(self::TYPES), true) ? $s['type'] : 'salary';

        return ['type' => $type, 'value' => $type === 'salary' ? 0 : (int) ($s['value'] ?? 0)];
    }

    /** Whether he is paid per parcel (and so sees "আমার আয়"). */
    public static function perParcel(): bool
    {
        return self::rule()['type'] !== 'salary';
    }

    public static function text(): string
    {
        $r = self::rule();

        return match ($r['type']) {
            'salary' => 'মাসিক বেতন (বক্সপ্রতি আলাদা আয় নেই)',
            'fixed' => 'প্রতি প্লেট '.BnDate::taka($r['value']),
            default => 'ডেলিভারি চার্জের '.Order::banglaDigits(rtrim(rtrim(number_format($r['value'] / 100, 2, '.', ''), '0'), '.')).'%',
        };
    }

    /** Called as a box is saved delivered (Order::booted). */
    public static function stamp(Order $order): void
    {
        if (! $order->shahidar_id || $order->shahidar_fee_paisa !== null) {
            return;
        }
        $r = self::rule();
        $order->shahidar_fee_paisa = match ($r['type']) {
            'salary' => 0,
            'fixed' => $r['value'] * max(1, (int) $order->plates),
            default => intdiv((int) $order->delivery_fee_paisa * $r['value'], 10000),
        };
    }

    /** "আমার আয়": owed and paid, with the detail. */
    public function income(User $shahidar): array
    {
        $boxes = Order::where('shahidar_id', $shahidar->id)->where('status', OrderStatus::Delivered)->where('shahidar_fee_paisa', '>', 0)
            ->with(['customer.user', 'buyer', 'shahidarPaySettlement'])->orderByDesc('service_date')->orderBy('meal_slot')->get();
        [$due, $paid] = $boxes->partition(fn (Order $o) => $o->shahidar_pay_settlement_id === null);

        return [
            'per_parcel' => self::perParcel(),
            'rule' => self::text(),
            'due_paisa' => (int) $due->sum('shahidar_fee_paisa'),
            'paid_paisa' => (int) $paid->sum('shahidar_fee_paisa'),
            'due_days' => $this->days($due),
            'payouts' => $paid->groupBy('shahidar_pay_settlement_id')->map(function (Collection $rows) {
                $s = $rows->first()->shahidarPaySettlement;

                return [
                    'id' => $s->id,
                    'on' => $s->created_at->timezone(DhakaTime::TZ)->toDateString(),
                    'day' => CookDay::dayName($s->created_at->timezone(DhakaTime::TZ)->toDateString()),
                    'amount_paisa' => (int) $s->amount_paisa,
                    'boxes' => $rows->count(),
                    'note' => $s->note,
                    'days' => $this->days($rows),
                ];
            })->sortByDesc('on')->values(),
        ];
    }

    /** The admin pays him everything he is owed. */
    /** @param  list<int>|null  $onlyOrderIds  F222: just these boxes (the money control page) */
    public function pay(User $shahidar, User $by, ?string $note = null, ?array $onlyOrderIds = null): Settlement
    {
        return DB::transaction(function () use ($shahidar, $by, $note, $onlyOrderIds) {
            $orders = Order::where('shahidar_id', $shahidar->id)->where('status', OrderStatus::Delivered)
                ->where('shahidar_fee_paisa', '>', 0)->whereNull('shahidar_pay_settlement_id')
                ->when($onlyOrderIds !== null, fn ($q) => $q->whereIn('id', $onlyOrderIds))->lockForUpdate()->get();
            // F222: differences from boxes changed after he was paid come with this pay
            $adjust = MoneyAdjustment::open()->where('party', 'rider')->where('party_id', $shahidar->id)->lockForUpdate()->get();
            if ($orders->isEmpty() && $adjust->isEmpty()) {
                throw ValidationException::withMessages(['shahidar' => 'এই এলাকা ম্যানেজারের পাওনা আয় নেই।']);
            }
            $amount = (int) $orders->sum('shahidar_fee_paisa') + (int) $adjust->sum('amount_paisa');
            $s = Settlement::create([
                'kind' => 'shahidar_pay',
                'shahidar_id' => $shahidar->id,
                'orders_count' => $orders->count(),
                'gross_paisa' => $amount,
                'amount_paisa' => $amount,
                'from_date' => $orders->min('service_date') ?? now('Asia/Dhaka')->toDateString(),
                'to_date' => $orders->max('service_date') ?? now('Asia/Dhaka')->toDateString(),
                'note' => $note ? mb_substr($note, 0, 200) : null,
                'settled_by' => $by->id,
            ]);
            Order::whereIn('id', $orders->pluck('id'))->update(['shahidar_pay_settlement_id' => $s->id]);
            MoneyAdjustment::whereIn('id', $adjust->pluck('id'))->update(['settlement_id' => $s->id, 'settled_at' => now()]);

            return $s;
        });
    }

    /** @return Collection<int, array{owed_paisa: int}> area manager id => owed */
    public static function owed(): Collection
    {
        return Order::where('status', OrderStatus::Delivered)->where('shahidar_fee_paisa', '>', 0)->whereNull('shahidar_pay_settlement_id')
            ->whereNotNull('shahidar_id')->selectRaw('shahidar_id, SUM(shahidar_fee_paisa) AS owed, COUNT(*) AS n')
            ->groupBy('shahidar_id')->get()->keyBy('shahidar_id');
    }

    private function days(Collection $boxes): array
    {
        return $boxes->groupBy(fn (Order $o) => Carbon::parse($o->service_date)->toDateString())
            ->map(fn (Collection $rows, string $date) => [
                'date' => $date,
                'day' => CookDay::dayName($date),
                'total_paisa' => (int) $rows->sum('shahidar_fee_paisa'),
                'rows' => $rows->map(fn (Order $o) => [
                    'order_id' => $o->id,
                    'customer' => $o->recipient()?->name ?: 'গ্রাহক',
                    'meal' => $o->meal_slot->label(),
                    'amount_paisa' => (int) $o->shahidar_fee_paisa,
                    'cash_paisa' => $o->paid_at && $o->collected_by === $o->shahidar_id ? $o->totalPaisa() : 0,
                ])->values(),
            ])->sortByDesc('date')->values()->all();
    }
}
