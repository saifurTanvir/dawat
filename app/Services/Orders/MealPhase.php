<?php

namespace App\Services\Orders;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * F171 (owner, 8 Dec): only the part of the day at hand stays open in every app. A meal is
 * "done" — and folds to one line — when each of its boxes is delivered, could not be
 * delivered or was cancelled. Owner: until every box is cleared, it stays open (no clock).
 */
class MealPhase
{
    private const FINAL = [OrderStatus::Delivered, OrderStatus::Failed, OrderStatus::Cancelled];

    /**
     * @param  Collection<int, Order>  $orders  this person's boxes for this meal today
     * @return array{done: bool, boxes: int, delivered: int, left: int, summary: string}
     */
    public static function state(Collection $orders, MealSlot $slot, bool $cash = false, bool $handedOver = false): array
    {
        $live = $orders->filter(fn (Order $o) => $o->status !== OrderStatus::Cancelled);
        // $cash (the area manager): a delivered box whose money he has not taken is not cleared yet.
        // $handedOver (the cook): her part ends when the area manager has picked the box up.
        $final = $handedOver ? [...self::FINAL, OrderStatus::PickedUp] : self::FINAL;
        $open = $live->filter(fn (Order $o) => ! in_array($o->status, $final, true)
            || ($cash && $o->status === OrderStatus::Delivered && ! $o->paid_at && ! $o->customer?->paysByBill()));
        $done = $live->isNotEmpty() && $open->isEmpty();
        $delivered = $live->where('status', OrderStatus::Delivered)->count();
        $failed = $live->where('status', OrderStatus::Failed)->count();

        $gone = $handedOver ? $live->whereIn('status', [OrderStatus::PickedUp, OrderStatus::Delivered])->count() : $delivered;
        $summary = $live->isEmpty()
            ? $slot->label().': কোনো বক্স ছিল না'
            : '✅ '.$slot->label().' শেষ · '.Order::banglaDigits((string) $gone).'/'.Order::banglaDigits((string) $live->count()).' বক্স '.($handedOver ? 'নিয়ে গেছেন' : 'পৌঁছেছে');
        if ($failed) {
            $summary .= ' · '.Order::banglaDigits((string) $failed).'টা পৌঁছানো যায়নি';
        }

        return ['done' => $done, 'boxes' => $live->count(), 'delivered' => $delivered, 'left' => $open->count(), 'summary' => $summary];
    }

    /**
     * The part of the day at hand: the first meal with boxes still going, else "tomorrow".
     *
     * @param  array<string, array{done: bool, boxes: int}>  $states  keyed by meal slot value
     */
    public static function focus(array $states): string
    {
        foreach (MealSlot::cases() as $slot) {
            $s = $states[$slot->value] ?? null;
            if ($s && $s['boxes'] > 0 && ! $s['done']) {
                return $slot->value;
            }
        }

        return 'tomorrow';
    }

    /** @return array<string, array> every meal's state for these boxes */
    public static function all(Collection $orders, bool $cash = false, bool $handedOver = false): array
    {
        return collect([MealSlot::Lunch, MealSlot::Dinner])->mapWithKeys(fn (MealSlot $s) => [
            $s->value => self::state($orders->filter(fn (Order $o) => $o->meal_slot === $s)->values(), $s, $cash, $handedOver),
        ])->all();
    }
}
