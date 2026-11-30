<?php

namespace App\Services\Posts;

use App\Enums\MealSlot;
use App\Enums\PostStatus;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Support\DhakaTime;
use Illuminate\Validation\ValidationException;

/**
 * F125 (owner, 30 Nov): Dawat takes at most one meal from a cook for each meal
 * of the day (breakfast, lunch, snack, dinner). The admin can allow a cook more
 * (Kitchen::max_posts_per_slot). A post the team hid does not count.
 */
class SlotLimit
{
    public static function postedToday(Kitchen $kitchen, MealSlot $slot): int
    {
        return Post::where('kitchen_id', $kitchen->id)
            ->where('meal_slot', $slot->value)
            ->where('status', '!=', PostStatus::Hidden->value)
            ->where('published_at', '>=', DhakaTime::startOfDay())
            ->count();
    }

    public static function isFull(Kitchen $kitchen, MealSlot $slot): bool
    {
        return self::postedToday($kitchen, $slot) >= $kitchen->postsPerSlot();
    }

    /** @return list<string> meal_slot values she can't post again today */
    public static function fullSlots(Kitchen $kitchen): array
    {
        return collect(MealSlot::cases())
            ->filter(fn (MealSlot $slot) => self::isFull($kitchen, $slot))
            ->map(fn (MealSlot $slot) => $slot->value)
            ->values()->all();
    }

    public static function message(Kitchen $kitchen, MealSlot $slot): string
    {
        $max = $kitchen->postsPerSlot();

        return $max === 1
            ? "আজ {$slot->of()} খাবার পোস্ট করা হয়ে গেছে। এক বেলায় একটাই খাবার নেওয়া হয় — আরেক বেলার জন্য পোস্ট দিতে পারেন।"
            : "আজ {$slot->of()} ".Order::banglaDigits((string) $max).'টা খাবার পোস্ট করা হয়ে গেছে, এর বেশি নেওয়া হয় না। আরেক বেলার জন্য পোস্ট দিতে পারেন।';
    }

    /** @throws ValidationException */
    public static function check(Kitchen $kitchen, MealSlot $slot): void
    {
        if (self::isFull($kitchen, $slot)) {
            throw ValidationException::withMessages(['meal_slot' => self::message($kitchen, $slot)]);
        }
    }
}
