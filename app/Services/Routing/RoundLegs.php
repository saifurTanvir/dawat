<?php

namespace App\Services\Routing;

use App\Models\RoundLeg;
use App\Models\RoundStop;
use App\Support\Geo\GeoPoint;
use Illuminate\Support\Collection;
use Throwable;

/**
 * F134: write down each leg of a round when the house is done, with what the
 * straight line and the road router expected, and sum them up for the admin.
 */
class RoundLegs
{
    public function record(RoundStop $stop): void
    {
        try {
            if (! $stop->started_at || ! $stop->picked_at || ! $stop->kitchen?->location) {
                return;
            }
            $prev = RoundStop::where('office_drop_id', $stop->office_drop_id)->where('shahidar_id', $stop->shahidar_id)
                ->where('kind', $stop->kind)->whereKeyNot($stop->id)->whereNotNull('picked_at')
                ->where('picked_at', '<=', $stop->picked_at)->where('picked_at', '>=', $stop->started_at)
                ->orderByDesc('picked_at')->with('kitchen')->first();
            [$from, $since, $kind] = $prev
                ? [$prev->kitchen?->location, $prev->picked_at, 'house']
                : [$stop->start_lat !== null ? GeoPoint::make($stop->start_lat, $stop->start_lng) : null, $stop->started_at, 'start'];
            $actual = (int) $since->diffInSeconds($stop->picked_at, true);
            if ($actual > 3 * 3600) {
                return; // a break, not a leg
            }

            $straight = $road = $source = null;
            if ($from) {
                $straight = app(StraightLineTravel::class)->matrix([$from, $stop->kitchen->location])[0][1];
                if (config('dawat.rounds.router') === 'osrm') {
                    $osrm = app(OsrmTravel::class);
                    $road = $osrm->matrix([$from, $stop->kitchen->location])[0][1];
                    $source = $osrm->lastSource;
                }
            }

            RoundLeg::create([
                'round_stop_id' => $stop->id, 'shahidar_id' => $stop->shahidar_id, 'kitchen_id' => $stop->kitchen_id,
                'kind' => $stop->kind, 'from' => $kind, 'straight_s' => $straight, 'road_s' => $road, 'road_source' => $source,
                'time_factor' => in_array($source, ['osrm', 'cache'], true) ? TimeFactor::get() : null,
                'actual_s' => $actual, 'cook_late' => $stop->cook_reply === 'late',
            ]);
        } catch (Throwable $e) {
            report($e); // never stop a pickup over a log line
        }
    }

    /**
     * Last $days days: how far off each way of guessing is. "ratio" is real ÷ planned
     * (median); 1.3 means rounds take 30% longer than planned. Legs where the cook
     * asked for more time, or houses with a service stop shorter than a minute, are left out.
     *
     * @return array{legs: int, straight: ?array{ratio: float, n: int}, road: ?array{ratio: float, n: int}, suggest: ?float}
     */
    public function summary(int $days = 30): array
    {
        $legs = RoundLeg::where('created_at', '>=', now()->subDays($days))->where('cook_late', false)->where('actual_s', '>=', 60)->get();
        $stat = function (Collection $rows, string $col) {
            $r = $rows->filter(fn (RoundLeg $l) => $l->{$col} > 30)->map(fn (RoundLeg $l) => $l->actual_s / $l->{$col})->sort()->values();

            return $r->isEmpty() ? null : ['ratio' => round($r[intdiv($r->count(), 2)], 2), 'n' => $r->count()];
        };
        $road = $stat($legs->whereIn('road_source', ['osrm', 'cache']), 'road_s');

        return [
            'legs' => $legs->count(),
            'straight' => $stat($legs, 'straight_s'),
            'road' => $road,
            // Only once there is enough to go on.
            // F162: from empty-road times (each leg's estimate ÷ the factor it was made with), so
            // changing the factor does not throw the next suggestion off.
            'suggest' => $road && $road['n'] >= 20 ? self::emptyRoadRatio($legs) : null,
        ];
    }

    /** Median of real ÷ empty-road time over road-routed legs. */
    private static function emptyRoadRatio(Collection $legs): ?float
    {
        $r = $legs->whereIn('road_source', ['osrm', 'cache'])->filter(fn (RoundLeg $l) => $l->road_s > 30)
            ->map(fn (RoundLeg $l) => $l->actual_s / ($l->road_s / max(0.2, (float) ($l->time_factor ?? 1.0))))->sort()->values();

        return $r->isEmpty() ? null : round(min(TimeFactor::MAX, max(TimeFactor::MIN, $r[intdiv($r->count(), 2)])), 2);
    }
}
