<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Kitchens\CookDay;
use App\Support\BnDate;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Simple customer journey: "টাকার হিসাব" and "দেওয়া টাকা" for a regular customer.
 *
 * Each delivered box is a line. "টাকা দিয়েছি" opens only once the area manager or
 * the team has written that the money came (orders.paid_at) — the customer then
 * confirms it (orders.customer_paid_at), one line or all at once, with 10 minutes
 * to take it back. Confirmed lines are the history, by month.
 */
class CustomerLedger
{
    public const UNDO_MINUTES = 10;

    /** Boxes they have not confirmed paying for, newest first. */
    public function due(Customer $customer): array
    {
        $rows = $this->boxes($customer)->whereNull('customer_paid_at')->get()->map(fn (Order $o) => $this->line($o));

        return [
            'rows' => $rows->values(),
            'total_paisa' => (int) $rows->sum('amount_paisa'),
            'offer_paisa' => (int) $rows->sum('offer_paisa'), // F217: the offers in this total
            'ready' => $rows->where('can_confirm', true)->count(),
        ];
    }

    /** What they paid, newest month first. */
    public function paid(Customer $customer): array
    {
        $rows = $this->boxes($customer)->whereNotNull('customer_paid_at')->get()
            ->map(fn (Order $o) => $this->line($o) + ['paid_on' => $o->customer_paid_at->toIso8601String()])
            ->sortByDesc('paid_on')->values();

        $months = $rows->groupBy(fn (array $r) => Carbon::parse($r['paid_on'])->timezone(DhakaTime::TZ)->format('Y-m'))
            ->map(fn (Collection $rs, string $ym) => [
                'month' => $ym,
                'label' => CookLedger::monthLabel($ym),
                'total_paisa' => (int) $rs->sum('amount_paisa'),
                'offer_paisa' => (int) $rs->sum('offer_paisa'), // F217
                'rows' => $rs->values(),
            ])->values();

        return ['months' => $months, 'total_paisa' => (int) $rows->sum('amount_paisa')];
    }

    public function confirm(Customer $customer, Order $order): void
    {
        DB::transaction(function () use ($customer, $order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->customer_id === $customer->id, 404);
            if ($order->customer_paid_at) {
                throw ValidationException::withMessages(['order' => 'এটা আগেই "দিয়েছি" লেখা আছে।']);
            }
            if (! $order->paid_at) {
                throw ValidationException::withMessages(['order' => 'এলাকা ম্যানেজার বা দাওয়াত টিম টাকা পাওয়ার কথা লিখলে তবে চাপতে পারবেন।']);
            }
            $order->forceFill(['customer_paid_at' => now()])->save();
        });
    }

    /** @return int lines confirmed */
    public function confirmAll(Customer $customer): int
    {
        return $this->boxes($customer)->whereNull('customer_paid_at')->whereNotNull('paid_at')->update(['customer_paid_at' => now()]);
    }

    public function undo(Customer $customer, Order $order): void
    {
        abort_unless($order->customer_id === $customer->id, 404);
        if (! $order->customer_paid_at || $order->customer_paid_at->lt(now()->subMinutes(self::UNDO_MINUTES))) {
            throw ValidationException::withMessages(['order' => '১০ মিনিট পেরিয়ে গেছে, এখন আর ফেরানো যাবে না। ভুল হলে এলাকা ম্যানেজারকে জানান।']);
        }
        $order->forceFill(['customer_paid_at' => null])->save();
    }

    private function boxes(Customer $customer)
    {
        return Order::where('customer_id', $customer->id)->where('status', OrderStatus::Delivered)
            ->orderByDesc('service_date')->orderBy('meal_slot');
    }

    private function line(Order $o): array
    {
        $date = Carbon::parse($o->service_date)->toDateString();
        $amount = $o->totalPaisa();

        return [
            'order_id' => $o->id,
            'date' => $date,
            'day' => CookDay::dayName($date),
            'meal' => $o->meal_slot->label(),
            'dish' => $o->title ?: 'ঘরের খাবার',
            'plates' => (int) $o->plates,
            'amount_paisa' => $amount,
            'amount' => BnDate::taka($amount),
            // F217: an offer shows as the old price struck through
            'full_paisa' => $amount + $o->offerOffPaisa(),
            // F218 (owner, 18 Dec): what the price is made of — food, delivery, the food box
            // F262: a flat price is one price, nothing to break down
            'food_paisa' => (int) $o->flat_paisa !== 0 ? $amount + $o->offerOffPaisa() : (int) $o->food_paisa,
            'delivery_paisa' => (int) $o->flat_paisa !== 0 ? 0 : (int) $o->delivery_fee_paisa + (int) $o->receiver_paisa,
            'box_paisa' => (int) $o->flat_paisa !== 0 ? 0 : (int) $o->box_customer_paisa,
            'offer_paisa' => $o->offerOffPaisa(),
            'can_confirm' => $o->paid_at !== null && $o->customer_paid_at === null,
            'can_undo' => $o->customer_paid_at !== null && $o->customer_paid_at->gt(now()->subMinutes(self::UNDO_MINUTES)),
        ];
    }
}
