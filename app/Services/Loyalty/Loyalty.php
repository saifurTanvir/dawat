<?php

namespace App\Services\Loyalty;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Owner (30 Dec): a loyalty scheme for every customer — regular (home and office) and one-time feed buyers alike.
 * - Every meal (one box, however many plates) that arrives earns 10 points. Points are only kept and shown for now.
 * - Meals are counted per person from the start day (owner: from 30 Dec, nothing before), in date and meal order;
 *   cancelled and failed boxes do not count. Every 5th meal is cheaper, in a cycle of 20:
 *   5th ৳10, 10th ৳20, 15th ৳30, 20th ৳40, then 25th ৳10 again, and so on.
 * - The discount is Dawat's (it goes in offer_paisa beside any offer, never below the food's price) — the cook's
 *   pay does not change. A box whose money is taken, or that is on a bill, keeps what it had.
 * - When a box is cancelled or moved, the person's later boxes are numbered again, so the discount stays on the right meal.
 */
final class Loyalty
{
    public const POINTS_PER_MEAL = 10;

    public const EVERY = 5;

    /** 5th, 10th, 15th, 20th meal of each cycle of 20. */
    public const STEPS_PAISA = [1000, 2000, 3000, 4000];

    private static bool $running = false;

    public static function start(): string
    {
        return (string) config('dawat.loyalty.start', '2026-12-30');
    }

    /** The discount on someone's n-th meal (0 for most). */
    public static function discountFor(int $no): int
    {
        if ($no < self::EVERY || $no % self::EVERY !== 0) {
            return 0;
        }

        return self::STEPS_PAISA[(intdiv($no, self::EVERY) - 1) % count(self::STEPS_PAISA)];
    }

    /** Whose meal this is: the regular customer's account, else the feed buyer. */
    public static function ownerId(Order $order): ?int
    {
        if ($order->customer_id) {
            return $order->relationLoaded('customer') ? $order->customer?->user_id : Customer::whereKey($order->customer_id)->value('user_id');
        }

        return $order->buyer_id ?: null;
    }

    /** All of a person's boxes from the start day. */
    public static function boxesOf(int $userId): Builder
    {
        $customers = Customer::where('user_id', $userId)->pluck('id');

        return Order::query()
            ->where(fn (Builder $q) => $q->where('buyer_id', $userId)->when($customers->isNotEmpty(), fn ($q) => $q->orWhereIn('customer_id', $customers)))
            ->whereDate('service_date', '>=', self::start());
    }

    private static function counts(Order $o): bool
    {
        return ! in_array($o->status, [OrderStatus::Cancelled, OrderStatus::Failed], true);
    }

    private static function fixed(Order $o): bool
    {
        return $o->paid_at !== null || $o->bill_id !== null || in_array($o->status, [OrderStatus::PickedUp, OrderStatus::Delivered], true);
    }

    /** Number this person's meals again and put each 5th meal's discount where it belongs. */
    public static function renumber(?int $userId): void
    {
        if (! $userId || self::$running) {
            return;
        }
        self::$running = true;
        try {
            $boxes = self::boxesOf($userId)->get()
                ->sortBy(fn (Order $o) => sprintf('%s-%d-%010d', $o->service_date->toDateString(), $o->meal_slot?->value === 'dinner' ? 2 : 1, $o->id))
                ->values();
            $n = 0;
            foreach ($boxes as $o) {
                $no = self::counts($o) ? ++$n : null;
                $o->loyalty_no = $no;
                if (! self::fixed($o)) {
                    $o->loyalty_paisa = $no ? self::discountFor($no) : 0;
                }
                if ($o->isDirty(['loyalty_no', 'loyalty_paisa'])) {
                    $o->save(); // Order::saving folds the discount into offer_paisa
                }
            }
        } finally {
            self::$running = false;
        }
    }

    /** What the customer's app shows. */
    public static function summary(int $userId): array
    {
        $boxes = self::boxesOf($userId)->get(['id', 'status', 'loyalty_no', 'loyalty_paisa', 'loyalty_points', 'service_date', 'meal_slot']);
        $counted = $boxes->whereNotNull('loyalty_no');
        $arrived = $boxes->where('status', OrderStatus::Delivered)->count();
        $count = (int) $counted->max('loyalty_no');
        $next = intdiv($count, self::EVERY) * self::EVERY + self::EVERY;

        return [
            'points' => (int) $boxes->sum('loyalty_points'),
            'meals' => $arrived,
            'booked' => $count,
            'next_no' => $next,
            'next_in' => $next - $count,
            'next_paisa' => self::discountFor($next),
            'saved_paisa' => (int) $boxes->where('status', OrderStatus::Delivered)->sum('loyalty_paisa'),
            'since' => self::start(),
        ];
    }

    /** @return Collection<int, Order> the meals that earned points, newest first */
    public static function history(int $userId): Collection
    {
        return self::boxesOf($userId)->whereNotNull('loyalty_no')->with('kitchen')
            ->orderByDesc('service_date')->orderByDesc('id')->limit(100)->get();
    }
}
