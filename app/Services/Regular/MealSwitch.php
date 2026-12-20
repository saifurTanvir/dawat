<?php

namespace App\Services\Regular;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\User;
use App\Services\Exceptions\DayOverride;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;

/**
 * Owner (20 Dec): each meal of a pair switched on or off for today or tomorrow, straight from
 * the জুটি page. What it shows comes from the boxes and choices; what it does is F176's
 * "আজ/কাল বদলান" (App\Services\Exceptions\DayOverride), so every rule and message stays the same.
 */
final class MealSwitch
{
    public const DAYS = ['today' => 'আজ', 'tomorrow' => 'কাল'];

    /** @return list<MealSlot> */
    public static function slots(): array
    {
        return CookDay::SLOTS;
    }

    public static function date(string $day): string
    {
        return $day === 'today' ? BookingPlanner::today() : CustomerDay::tomorrow();
    }

    /**
     * Where one meal stands.
     *
     * @return array{on: bool, tone: string, text: string, locked: bool}
     */
    public static function state(Customer $customer, string $day, MealSlot $slot): array
    {
        $date = self::date($day);
        if ($day === 'today') {
            $order = Order::where('customer_id', $customer->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->latest('id')->first();
            if ($order) {
                return match ($order->status) {
                    OrderStatus::Delivered, OrderStatus::PickedUp => ['on' => true, 'tone' => 'done', 'text' => $order->status->label(), 'locked' => true],
                    OrderStatus::Booked => ['on' => true, 'tone' => 'on', 'text' => 'বক্স '.$order->code(), 'locked' => false],
                    OrderStatus::Asking => ['on' => true, 'tone' => 'wait', 'text' => 'দামের উত্তরের অপেক্ষায়', 'locked' => false],
                    default => ['on' => false, 'tone' => 'cancel', 'text' => 'বাতিল'.($order->cancel_reason ? ' — '.$order->cancel_reason : ''), 'locked' => false],
                };
            }
        }
        $choice = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->first();
        $usual = in_array($slot->value, $customer->meal_slots ?? [], true) && $customer->takesOn($date)
            && ! CustomerPause::where('customer_id', $customer->id)->covering($date)->exists();
        $on = match ($choice?->choice) {
            'skip' => false,
            'extra' => true,
            default => $usual,
        };

        return ['on' => $on, 'tone' => $on ? 'on' : 'off', 'text' => $on ? ($day === 'today' ? 'বক্স হবে' : 'খাবেন') : ($choice?->choice === 'skip' ? 'বন্ধ করা' : 'বুকিংয়ে নেই'), 'locked' => false];
    }

    /** @return array<string, array{on: bool, tone: string, text: string, locked: bool}> "today.lunch" => state */
    public static function states(Customer $customer): array
    {
        $out = [];
        foreach (self::DAYS as $day => $_) {
            foreach (self::slots() as $slot) {
                $out[$day.'.'.$slot->value] = self::state($customer, $day, $slot);
            }
        }

        return $out;
    }

    /** Switch one meal on or off; nothing happens when it already is. Returns whether it changed. */
    public function set(Customer $customer, string $day, MealSlot $slot, bool $on, User $by, string $reason): bool
    {
        $now = self::state($customer, $day, $slot);
        if ($now['on'] === $on || $now['locked']) {
            return false;
        }
        $o = app(DayOverride::class);
        $day === 'today'
            ? $o->customerToday($customer, $slot, $on, $by, $reason)
            : $o->customerTomorrow($customer, $slot, $on, $by, $reason);

        return true;
    }
}
