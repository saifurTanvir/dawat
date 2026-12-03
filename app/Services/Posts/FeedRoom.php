<?php

namespace App\Services\Posts;

use App\Enums\MealSlot;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use Illuminate\Validation\ValidationException;

/**
 * Owner, 3 Dec: a cook gives at most her plates per meal (default 1; the admin
 * can set 2–3). Her regular customers come first; only what is left can go on
 * the public feed ("আজকের দাওয়াত"). A cook whose plates are all taken by her
 * regulars can't post there, and is told plainly why.
 */
final class FeedRoom
{
    /** @return array{cap: int, regular: int, people: int, free: int} */
    public static function for(Kitchen $kitchen, MealSlot $slot): array
    {
        $customers = Pairing::open()->where('kitchen_id', $kitchen->id)->with('customer')->get()
            ->map(fn (Pairing $p) => $p->customer)
            ->filter(fn ($c) => $c && in_array($slot->value, $c->meal_slots ?? [], true));
        $regular = (int) $customers->sum(fn ($c) => max(1, (int) $c->plates));
        $cap = $kitchen->platesPerDay();

        return ['cap' => $cap, 'regular' => $regular, 'people' => $customers->count(), 'free' => max(0, $cap - $regular)];
    }

    /** Why she can't put (more) plates on the feed for this meal, or null. */
    public static function why(array $room, MealSlot $slot): ?string
    {
        if ($room['free'] > 0) {
            return null;
        }
        $bn = fn (int $n) => Order::banglaDigits((string) $n);

        return "আপনার {$slot->of()} সীমা {$bn($room['cap'])} প্লেট, আর আপনার {$bn($room['people'])} জন নিয়মিত গ্রাহক আছেন — তাই এই বেলায় আশেপাশের সবার জন্য পোস্ট দিতে পারবেন না। সীমা বাড়াতে দাওয়াত টিমকে বলুন।";
    }

    /** For any post she makes for the feed: $plates on top of her regulars must fit. */
    public static function check(Kitchen $kitchen, MealSlot $slot, int $plates, string $field = 'plates_total'): void
    {
        $room = self::for($kitchen, $slot);
        if ($plates <= $room['free']) {
            return;
        }
        $bn = fn (int $n) => Order::banglaDigits((string) $n);
        throw ValidationException::withMessages([$field => self::why($room, $slot)
            ?? "{$slot->of()} আপনি সবার জন্য সর্বোচ্চ {$bn($room['free'])} প্লেট দিতে পারবেন (সীমা {$bn($room['cap'])}, নিয়মিত গ্রাহকের {$bn($room['regular'])} প্লেট)।"]);
    }
}
