<?php

namespace App\Services\Shahidars;

use App\Models\AreaManagerBox;
use App\Models\BoxRound;
use App\Models\BoxRoundStop;
use App\Models\BoxSupply;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Money\CookLedger;
use App\Services\Regular\OfficeRounds;
use App\Services\Routing\RouteOrder;
use App\Services\Routing\TravelTimes;
use App\Support\DhakaTime;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner, 3 Dec: taking empty one-time boxes round the cooks. He says how many
 * each cook should have; the app works out how many each needs and the total
 * to carry, then gives him the cooks in the quickest order from where he is
 * and back (the same route-finder as the office round, our own road map),
 * one map link at a time. Each "দিয়েছি" is a box entry for that cook.
 *
 * Also: the boxes Dawat gave each area manager, and how many he has used —
 * every plate picked up uses one — month by month, for the admin.
 */
class BoxRounds
{
    /** Minutes at each house. */
    public const SERVICE_MIN = 3;

    /** What each of his cooks needs to have $perCook boxes, and the total to carry. */
    public function plan(User $me, int $perCook): array
    {
        $rows = $this->kitchens($me)->map(function (Kitchen $k) use ($perCook) {
            $left = BoxStock::forKitchen($k)['left'];

            return ['id' => $k->id, 'name' => $k->display_name, 'left' => $left, 'boxes' => max(0, $perCook - max(0, $left))];
        })->filter(fn (array $r) => $r['boxes'] > 0)->sortByDesc('boxes')->values();

        return [
            'per_cook' => $perCook,
            'cooks' => $rows,
            'total' => (int) $rows->sum('boxes'),
            'in_hand' => self::inHand($me),
        ];
    }

    /** Boxes Dawat gave him, less those he left with cooks. */
    public static function inHand(User $me): int
    {
        return (int) AreaManagerBox::where('shahidar_id', $me->id)->sum('boxes')
            - (int) BoxSupply::where('shahidar_id', $me->id)->sum('boxes');
    }

    public function start(User $me, int $perCook, ?float $lat, ?float $lng): BoxRound
    {
        $plan = $this->plan($me, $perCook);
        if (! $plan['cooks']->count()) {
            throw ValidationException::withMessages(['per_cook' => 'সব গৃহিণীর কাছে এতটা বক্স আগে থেকেই আছে — এখন কাউকে দিতে হবে না।']);
        }
        $kitchens = Kitchen::whereIn('id', $plan['cooks']->pluck('id'))->get()->keyBy('id');
        $from = $lat !== null && $lng !== null ? GeoPoint::make($lat, $lng) : null;
        $order = $this->order($plan['cooks']->pluck('id')->all(), $kitchens, $from);
        $need = $plan['cooks']->keyBy('id');

        return DB::transaction(function () use ($me, $perCook, $lat, $lng, $order, $need) {
            // One round at a time: an unfinished one ends here.
            BoxRound::where('shahidar_id', $me->id)->whereNull('finished_at')->update(['finished_at' => now()]);
            $round = BoxRound::create(['shahidar_id' => $me->id, 'per_cook' => $perCook, 'start_lat' => $lat, 'start_lng' => $lng, 'started_at' => now()]);
            foreach ($order as $i => $kitchenId) {
                $round->stops()->create(['kitchen_id' => $kitchenId, 'position' => $i + 1, 'boxes' => $need[$kitchenId]['boxes']]);
            }

            return $round;
        });
    }

    public function current(User $me): ?BoxRound
    {
        return BoxRound::where('shahidar_id', $me->id)->whereNull('finished_at')->latest('id')->first();
    }

    /** "দিয়েছি": what he actually left with her (the count can change at her door). */
    public function give(User $me, BoxRoundStop $stop, int $boxes): void
    {
        $this->mine($me, $stop);
        DB::transaction(function () use ($me, $stop, $boxes) {
            $stop = BoxRoundStop::whereKey($stop->id)->lockForUpdate()->firstOrFail();
            if ($stop->done_at) {
                throw ValidationException::withMessages(['boxes' => 'এই বাসা আগেই হয়ে গেছে।']);
            }
            $supply = $boxes > 0 ? app(BoxStock::class)->give($stop->kitchen, $me, $boxes, 'বক্সের রাউন্ড') : null;
            $stop->forceFill(['given' => $boxes, 'box_supply_id' => $supply?->id, 'done_at' => now()])->save();
            $this->closeIfDone($stop->round);
        });
    }

    /** "এখন না": nothing left here this time. */
    public function skip(User $me, BoxRoundStop $stop): void
    {
        $this->mine($me, $stop);
        if (! $stop->done_at) {
            $stop->forceFill(['given' => 0, 'done_at' => now()])->save();
            $this->closeIfDone($stop->round);
        }
    }

    public function finish(User $me, BoxRound $round): void
    {
        abort_unless($round->shahidar_id === $me->id, 404);
        $round->forceFill(['finished_at' => $round->finished_at ?? now()])->save();
    }

    public function view(BoxRound $round): array
    {
        $stops = $round->stops()->with(['kitchen.user', 'kitchen.area'])->get();
        $next = $stops->first(fn (BoxRoundStop $s) => ! $s->done_at);

        return [
            'id' => $round->id,
            'per_cook' => $round->per_cook,
            'total' => (int) $stops->sum('boxes'),
            'given' => (int) $stops->sum('given'),
            'finished' => $round->finished_at !== null,
            'next_id' => $next?->id,
            'back_url' => $round->start_lat !== null ? OfficeRounds::mapUrl(GeoPoint::make($round->start_lat, $round->start_lng), null) : null,
            'stops' => $stops->map(fn (BoxRoundStop $s) => [
                'id' => $s->id,
                'position' => $s->position,
                'name' => $s->kitchen->display_name,
                'owner' => $s->kitchen->user?->name,
                'phone' => $s->kitchen->user?->phone,
                'address' => trim(($s->kitchen->pickup_address ?? '').', '.($s->kitchen->area?->name ?? ''), ', '),
                // The area manager's own cooks, on his box round (owner, 3 Dec; CLAUDE.md).
                'map_url' => OfficeRounds::mapUrl($s->kitchen->location, trim(($s->kitchen->pickup_address ?? '').', '.($s->kitchen->area?->name ?? 'ঢাকা'), ', ')),
                'has_pin' => (bool) $s->kitchen->location,
                'boxes' => $s->boxes,
                'given' => $s->given,
                'done' => $s->done_at !== null,
            ])->values(),
        ];
    }

    /**
     * For the admin: each area manager's boxes — given by Dawat, used (a plate
     * picked up uses a box) month by month since his first boxes, and left.
     *
     * @return Collection<int, array>
     */
    public static function ledger(): Collection
    {
        $ids = AreaManagerBox::distinct()->pluck('shahidar_id')
            ->merge(User::role(Roles::SHAHIDAR)->pluck('id'))->unique();

        return User::whereIn('id', $ids)->orderBy('name')->get()->map(function (User $am) {
            $given = (int) AreaManagerBox::where('shahidar_id', $am->id)->sum('boxes');
            $first = AreaManagerBox::where('shahidar_id', $am->id)->min('given_at');
            $months = $first
                ? Order::where('shahidar_id', $am->id)->whereNotNull('picked_at')->where('picked_at', '>=', $first)
                    ->get(['picked_at', 'plates'])
                    ->groupBy(fn (Order $o) => $o->picked_at->timezone(DhakaTime::TZ)->format('Y-m'))
                    ->map(fn (Collection $rows, string $ym) => ['month' => $ym, 'label' => CookLedger::monthLabel($ym), 'plates' => (int) $rows->sum('plates')])
                    ->sortKeysDesc()->values()
                : collect();
            $used = (int) $months->sum('plates');

            return [
                'shahidar' => $am,
                'given' => $given,
                'used' => $used,
                'left' => $given - $used,
                'at_cooks' => (int) BoxSupply::where('shahidar_id', $am->id)->sum('boxes'),
                'months' => $months,
                'entries' => AreaManagerBox::where('shahidar_id', $am->id)->with('giver')->latest('given_at')->limit(10)->get(),
            ];
        })->filter(fn (array $r) => $r['given'] > 0 || $r['shahidar']->hasRole(Roles::SHAHIDAR))->values();
    }

    public static function giveToAreaManager(User $am, User $by, int $boxes, ?string $note): AreaManagerBox
    {
        if ($boxes < 1) {
            throw ValidationException::withMessages(['boxes' => 'কতটা বক্স দিলেন লিখুন।']);
        }

        return AreaManagerBox::create(['shahidar_id' => $am->id, 'boxes' => $boxes, 'note' => filled($note) ? mb_substr(trim($note), 0, 200) : null,
            'given_by' => $by->id, 'given_at' => now()]);
    }

    private function kitchens(User $me): Collection
    {
        return Kitchen::whereIn('id', Pairing::open()->where('shahidar_id', $me->id)->select('kitchen_id'))->get();
    }

    /** The quickest way round: from where he is, every cook, and back. Cooks without a pin go last. */
    private function order(array $ids, Collection $kitchens, ?GeoPoint $from): array
    {
        $pinned = array_values(array_filter($ids, fn ($id) => $kitchens[$id]->location));
        $rest = array_values(array_diff($ids, $pinned));
        if (count($pinned) < 2) {
            return array_merge($pinned, $rest);
        }
        $points = array_map(fn ($id) => $kitchens[$id]->location, $pinned);
        if ($from) {
            $points[] = $from;
        }
        $table = app(TravelTimes::class)->matrix($points);
        $n = count($pinned);
        $travel = array_map(fn ($i) => array_map(fn ($j) => $table[$i][$j], range(0, $n - 1)), range(0, $n - 1));
        $fromStart = array_map(fn ($j) => $from ? $table[$n][$j] : null, range(0, $n - 1));
        $toEnd = array_map(fn ($i) => $from ? $table[$i][$n] : null, range(0, $n - 1));
        $best = RouteOrder::best($travel, $fromStart, $toEnd, array_fill(0, $n, 0), Carbon::now()->getTimestamp(), self::SERVICE_MIN * 60);

        return array_merge(array_map(fn ($i) => $pinned[$i], $best), $rest);
    }

    private function mine(User $me, BoxRoundStop $stop): void
    {
        abort_unless($stop->round?->shahidar_id === $me->id, 404);
    }

    private function closeIfDone(BoxRound $round): void
    {
        if (! $round->stops()->whereNull('done_at')->exists()) {
            $round->forceFill(['finished_at' => now()])->save();
        }
    }
}
