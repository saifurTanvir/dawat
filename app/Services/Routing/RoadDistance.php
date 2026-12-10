<?php

namespace App\Services\Routing;

use App\Support\Geo\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * F179: metres by road between points, from our own OSRM (never a paid map). The
 * shortest road between two pins — never the way the rider really rode — so a
 * detour is not paid. Pairs are kept a month; a dead router or a pair without a
 * road falls back to the straight line × the road factor.
 */
class RoadDistance
{
    /** What the last matrix() used: "osrm", "cache" or "straight". */
    public string $lastSource = 'straight';

    /**
     * @param  list<GeoPoint>  $points
     * @return list<list<int>> metres from point i to point j
     */
    public function matrix(array $points): array
    {
        $keys = array_map(fn (GeoPoint $p) => sprintf('%.5f,%.5f', $p->lng, $p->lat), $points);
        $m = [];
        $missing = false;
        foreach ($keys as $i => $a) {
            foreach ($keys as $j => $b) {
                $m[$i][$j] = $i === $j ? 0 : Cache::get(self::pairKey($a, $b));
                $missing = $missing || $m[$i][$j] === null;
            }
        }
        $this->lastSource = 'cache';

        if ($missing && config('dawat.rounds.router') === 'osrm' && ! Cache::has(OsrmTravel::DOWN_KEY)) {
            try {
                $res = Http::timeout(3)->connectTimeout(1)
                    ->get(rtrim((string) config('dawat.rounds.osrm_url'), '/').'/table/v1/bike/'.implode(';', $keys), ['annotations' => 'distance']);
                $metres = $res->successful() && $res->json('code') === 'Ok' ? $res->json('distances') : null;
                if (! is_array($metres)) {
                    throw new \RuntimeException('OSRM answered '.$res->status().': '.mb_substr($res->body(), 0, 200));
                }
                foreach ($keys as $i => $a) {
                    foreach ($keys as $j => $b) {
                        $d = $metres[$i][$j] ?? null;
                        if ($i !== $j && $d !== null) {
                            $m[$i][$j] = (int) round($d);
                            Cache::put(self::pairKey($a, $b), $m[$i][$j], now()->addDays(30));
                        }
                    }
                }
                $this->lastSource = 'osrm';
            } catch (Throwable $e) {
                Cache::put(OsrmTravel::DOWN_KEY, true, now()->addMinutes(5));
                Log::warning('osrm distance unavailable, using straight lines', ['error' => $e->getMessage()]);
            }
        }

        $factor = (float) config('dawat.rounds.road_factor', 1.4);
        foreach ($m as $i => $row) {
            foreach ($row as $j => $v) {
                if ($v === null) {
                    $m[$i][$j] = (int) round($points[$i]->distanceTo($points[$j]) * $factor);
                    $this->lastSource = 'straight';
                }
            }
        }

        return $m;
    }

    private static function pairKey(string $a, string $b): string
    {
        return 'osrm:metres:'.$a.';'.$b;
    }
}
