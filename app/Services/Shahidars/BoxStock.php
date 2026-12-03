<?php

namespace App\Services\Shahidars;

use App\Models\BoxSupply;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Support\DhakaTime;
use Illuminate\Validation\ValidationException;

/**
 * Owner, 3 Dec: one-time boxes, no return round. Each cook holds boxes the
 * area manager left with her; each plate picked up from her uses one, counted
 * from her first supply. Under LOW left is a red alert; "full" is about a
 * week of her regular customers' meals.
 */
class BoxStock
{
    public const LOW = 3;

    public const UNDO_MINUTES = 10;

    /** @return array{given: int, used: int, left: int, week: int} */
    public static function forKitchen(Kitchen $kitchen): array
    {
        $first = BoxSupply::where('kitchen_id', $kitchen->id)->min('given_at');
        $given = (int) BoxSupply::where('kitchen_id', $kitchen->id)->sum('boxes');
        $used = $first ? (int) Order::where('kitchen_id', $kitchen->id)->whereNotNull('picked_at')->where('picked_at', '>=', $first)->sum('plates') : 0;
        $week = (int) Pairing::open()->where('kitchen_id', $kitchen->id)->with('customer')->get()
            ->sum(fn (Pairing $p) => count($p->customer->meal_slots ?? []) * count($p->customer->weekdays ?? []) * max(1, (int) $p->customer->plates));

        return ['given' => $given, 'used' => $used, 'left' => $given - $used, 'week' => max($week, self::LOW + 1)];
    }

    /** "বক্সের হিসাব": every cook of his, lowest first. */
    public function forShahidar(User $me): array
    {
        $kitchens = Kitchen::whereIn('id', Pairing::open()->where('shahidar_id', $me->id)->select('kitchen_id'))->with('user')->get();

        $rows = $kitchens->map(function (Kitchen $k) {
            $s = self::forKitchen($k);
            $history = BoxSupply::where('kitchen_id', $k->id)->with('shahidar')->latest('given_at')->limit(10)->get();

            return [
                'id' => $k->id,
                'name' => $k->display_name,
                'owner' => $k->user?->name,
                'phone' => $k->user?->phone,
                'left' => $s['left'],
                'given' => $s['given'],
                'used' => $s['used'],
                'low' => $s['left'] < self::LOW,
                'to_full' => max(0, $s['week'] - $s['left']),
                'history' => $history->map(fn (BoxSupply $b) => [
                    'id' => $b->id,
                    'day' => CookDay::dayName($b->given_at->timezone(DhakaTime::TZ)->toDateString()),
                    'boxes' => $b->boxes,
                    'by' => $b->shahidar?->name,
                    'note' => $b->note,
                    'can_undo' => $b->created_at->gt(now()->subMinutes(self::UNDO_MINUTES)),
                ])->values(),
            ];
        })->sortBy([['low', 'desc'], ['left', 'asc']])->values();

        return ['low' => self::LOW, 'low_count' => $rows->where('low', true)->count(), 'cooks' => $rows];
    }

    public function give(Kitchen $kitchen, User $by, int $boxes, ?string $note): BoxSupply
    {
        if ($boxes < 1) {
            throw ValidationException::withMessages(['boxes' => 'কতটা বক্স দিলেন লিখুন।']);
        }

        return BoxSupply::create(['kitchen_id' => $kitchen->id, 'shahidar_id' => $by->id, 'boxes' => $boxes,
            'note' => filled($note) ? mb_substr(trim($note), 0, 200) : null, 'given_at' => now()]);
    }

    /** Typed wrong: gone within 10 minutes. */
    public function undo(BoxSupply $supply, User $by): void
    {
        if ($supply->shahidar_id !== $by->id || $supply->created_at->lt(now()->subMinutes(self::UNDO_MINUTES))) {
            throw ValidationException::withMessages(['boxes' => '১০ মিনিট পেরিয়ে গেছে, এখন আর মোছা যাবে না। দাওয়াত টিমকে জানান।']);
        }
        $supply->delete();
    }

    /** Silence: kept for callers that want only the count. */
    public static function left(Kitchen $kitchen): int
    {
        return self::forKitchen($kitchen)['left'];
    }
}
