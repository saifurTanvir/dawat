<?php

namespace App\Services\Kitchens;

use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\BnDate;
use Illuminate\Support\Collection;

/**
 * F186 (owner, 11 Dec): when the rider takes her boxes, the cook hears it at once —
 * how many, who took them, and what she earns for them (Dawat pays by bKash or by hand).
 */
final class CookPickupNotice
{
    /** @param  Collection<int, Order>  $orders */
    public static function tell(?Kitchen $kitchen, Collection $orders, User $rider): void
    {
        if (! $kitchen || $orders->isEmpty()) {
            return;
        }
        $earn = (int) $orders->sum(fn (Order $o) => (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa);
        Push::toUser($kitchen->user_id, '✅ '.Order::banglaDigits((string) $orders->count()).'টা বক্স নিয়ে গেলেন '.$rider->name,
            'এই বক্সগুলোর জন্য আপনি পাবেন '.BnDate::taka($earn).'। টাকা দাওয়াত আপনার বিকাশে বা হাতে দেবে — "টাকার হিসাব" পাতায় দেখুন।',
            '/cook/money', 'picked-'.$kitchen->id.'-'.$orders->first()->id);
    }
}
