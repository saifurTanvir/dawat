<?php

namespace App\Services\Routing;

use App\Support\Geo\GeoPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * F134: real road times from our own OSRM (deploy/setup-osrm.sh), built from
 * OpenStreetMap — free, on our server, never Google.
 *
 * Homes and offices do not move, so each pair's time is kept for a month and
 * only new pairs are asked for. If the router is down or a pair has no road,
 * that pair falls back to the straight line × road factor, and a dead router is
 * not asked again for five minutes. Times are multiplied by ROUND_TIME_FACTOR,
 * which the plan-vs-actual page (F134) helps set from real rounds.
 */
class OsrmTravel implements TravelTimes
{
    public const DOWN_KEY = 'osrm:down';

    /** What the last matrix() used: "osrm", "cache", "straight" (for logs and the admin page). */
    public string $lastSource = 'straight';

    public function __construct(private readonly StraightLineTravel $straight) {}

    public function name(): string
    {
        return 'osrm';
    }

    public function matrix(array $points): array
    {
        $n = count($points);
        $factor = max(0.2, (float) config('dawat.rounds.time_factor', 1.0));
        $keys = array_map(fn (GeoPoint $p) => sprintf('%.5f,%.5f', $p->lng, $p->lat), $points);

        // 1) What we already know.
        $m = [];
        $missing = false;
        foreach ($keys as $i => $a) {
            foreach ($keys as $j => $b) {
                if ($i === $j) {
                    $m[$i][$j] = 0;

                    continue;
                }
                $m[$i][$j] = Cache::get(self::pairKey($a, $b));
                $missing = $missing || $m[$i][$j] === null;
            }
        }
        $this->lastSource = 'cache';

        // 2) Ask the router once for the whole table, keep every pair.
        if ($missing && ! Cache::has(self::DOWN_KEY)) {
            try {
                $res = Http::timeout(3)->connectTimeout(1)
                    ->get(rtrim((string) config('dawat.rounds.osrm_url'), '/').'/table/v1/bike/'.implode(';', $keys), ['annotations' => 'duration']);
                $durations = $res->successful() && $res->json('code') === 'Ok' ? $res->json('durations') : null;
                if (! is_array($durations)) {
                    throw new \RuntimeException('OSRM answered '.$res->status().': '.mb_substr($res->body(), 0, 200));
                }
                foreach ($keys as $i => $a) {
                    foreach ($keys as $j => $b) {
                        $d = $durations[$i][$j] ?? null;
                        if ($i !== $j && $d !== null) {
                            $m[$i][$j] = (int) round($d);
                            Cache::put(self::pairKey($a, $b), $m[$i][$j], now()->addDays(30));
                        }
                    }
                }
                $this->lastSource = 'osrm';
            } catch (Throwable $e) {
                Cache::put(self::DOWN_KEY, true, now()->addMinutes(5));
                Log::warning('osrm unavailable, using straight lines', ['error' => $e->getMessage()]);
            }
        }

        // 3) Anything still unknown: the straight line.
        $line = null;
        foreach ($m as $i => $row) {
            foreach ($row as $j => $v) {
                if ($v === null) {
                    $line ??= $this->straight->matrix($points);
                    $m[$i][$j] = $line[$i][$j];
                    $this->lastSource = 'straight';
                } elseif ($i !== $j) {
                    $m[$i][$j] = (int) round($v * $factor);
                }
            }
        }

        return $m;
    }

    private static function pairKey(string $a, string $b): string
    {
        return 'osrm:pair:'.$a.';'.$b;
    }
}
