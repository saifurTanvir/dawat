<?php

namespace App\Services\Routing;

/**
 * The fallback: straight-line distance × a road factor at the area manager's
 * speed (F95). Used when no road router is set up, or when it does not answer.
 */
class StraightLineTravel implements TravelTimes
{
    public function matrix(array $points): array
    {
        $mps = max(1.0, (float) config('dawat.rounds.speed_kmh', 15)) * 1000 / 3600;
        $factor = (float) config('dawat.rounds.road_factor', 1.4);
        $m = [];
        foreach ($points as $i => $a) {
            foreach ($points as $j => $b) {
                $m[$i][$j] = $i === $j ? 0 : (int) round($a->distanceTo($b) * $factor / $mps);
            }
        }

        return $m;
    }

    public function name(): string
    {
        return 'straight';
    }
}
