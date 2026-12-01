<?php

namespace App\Services\Routing;

/**
 * F132: the best order to visit a few houses, for the whole round — not just
 * "the nearest next". It minimises the time he reaches the end (the office on
 * a pickup round), counting travel, the minutes at each house, and waiting
 * for a cook who is not ready yet.
 *
 * Up to EXACT_MAX houses it tries every order (dynamic programming, well under
 * a second); above that it starts from "soonest next" and improves the order
 * by moving houses and reversing stretches until nothing gets shorter.
 */
class RouteOrder
{
    public const EXACT_MAX = 14;

    /**
     * @param  list<list<int>>  $travel  seconds between houses i and j
     * @param  list<?int>  $fromStart  seconds from where he is to each house; null = start unknown (free start)
     * @param  list<?int>  $toEnd  seconds from each house to the end; null = no fixed end
     * @param  list<int>  $ready  unix time each house is ready (0 = any time)
     * @return list<int> house indexes in visiting order
     */
    public static function best(array $travel, array $fromStart, array $toEnd, array $ready, int $startAt, int $service): array
    {
        $n = count($travel);
        if ($n <= 1) {
            return $n ? [0] : [];
        }

        return $n <= self::EXACT_MAX
            ? self::exact($travel, $fromStart, $toEnd, $ready, $startAt, $service)
            : self::improve(self::greedy($travel, $fromStart, $ready, $startAt, $service), $travel, $fromStart, $toEnd, $ready, $startAt, $service);
    }

    /** When he reaches the end following $order (unix time). */
    public static function finish(array $order, array $travel, array $fromStart, array $toEnd, array $ready, int $startAt, int $service): int
    {
        $t = $startAt;
        $prev = null;
        foreach ($order as $i) {
            $t += $prev === null ? (int) ($fromStart[$i] ?? 0) : $travel[$prev][$i];
            $t = max($t, $ready[$i] ?? 0) + $service;
            $prev = $i;
        }

        return $t + ($prev === null ? 0 : (int) ($toEnd[$prev] ?? 0));
    }

    /** @return list<int> */
    private static function exact(array $travel, array $fromStart, array $toEnd, array $ready, int $startAt, int $service): array
    {
        $n = count($travel);
        $full = (1 << $n) - 1;
        $best = [];   // [mask][last] => time he leaves "last"
        $parent = [];
        for ($j = 0; $j < $n; $j++) {
            $best[1 << $j][$j] = max($startAt + (int) ($fromStart[$j] ?? 0), $ready[$j] ?? 0) + $service;
        }
        for ($mask = 1; $mask <= $full; $mask++) {
            if (! isset($best[$mask])) {
                continue;
            }
            foreach ($best[$mask] as $last => $t) {
                for ($k = 0; $k < $n; $k++) {
                    if ($mask & (1 << $k)) {
                        continue;
                    }
                    $next = $mask | (1 << $k);
                    $tk = max($t + $travel[$last][$k], $ready[$k] ?? 0) + $service;
                    if (! isset($best[$next][$k]) || $tk < $best[$next][$k]) {
                        $best[$next][$k] = $tk;
                        $parent[$next][$k] = $last;
                    }
                }
            }
        }

        $end = null;
        $endT = PHP_INT_MAX;
        foreach ($best[$full] as $last => $t) {
            $f = $t + (int) ($toEnd[$last] ?? 0);
            if ($f < $endT || ($f === $endT && $last < $end)) {
                [$end, $endT] = [$last, $f];
            }
        }

        $order = [];
        $mask = $full;
        while ($end !== null) {
            $order[] = $end;
            $prev = $parent[$mask][$end] ?? null;
            $mask &= ~(1 << $end);
            $end = $prev;
        }

        return array_reverse($order);
    }

    /** Soonest-next: always the house he can leave earliest. @return list<int> */
    private static function greedy(array $travel, array $fromStart, array $ready, int $startAt, int $service): array
    {
        $left = range(0, count($travel) - 1);
        $order = [];
        $t = $startAt;
        $prev = null;
        while ($left) {
            $pick = null;
            $pickT = PHP_INT_MAX;
            foreach ($left as $i) {
                $ti = max($t + ($prev === null ? (int) ($fromStart[$i] ?? 0) : $travel[$prev][$i]), $ready[$i] ?? 0);
                if ($ti < $pickT) {
                    [$pick, $pickT] = [$i, $ti];
                }
            }
            $order[] = $pick;
            $t = $pickT + $service;
            $prev = $pick;
            $left = array_values(array_diff($left, [$pick]));
        }

        return $order;
    }

    /** Move one house elsewhere, or reverse a stretch, while it makes the round shorter. @return list<int> */
    private static function improve(array $order, array $travel, array $fromStart, array $toEnd, array $ready, int $startAt, int $service): array
    {
        $cost = fn (array $o) => self::finish($o, $travel, $fromStart, $toEnd, $ready, $startAt, $service);
        $bestT = $cost($order);
        $n = count($order);
        for ($round = 0, $better = true; $better && $round < 50; $round++) {
            $better = false;
            // Reverse a stretch (2-opt).
            for ($i = 0; $i < $n - 1; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $try = array_merge(array_slice($order, 0, $i), array_reverse(array_slice($order, $i, $j - $i + 1)), array_slice($order, $j + 1));
                    if (($t = $cost($try)) < $bestT) {
                        [$order, $bestT, $better] = [$try, $t, true];
                    }
                }
            }
            // Move one house (or-opt).
            for ($i = 0; $i < $n; $i++) {
                for ($j = 0; $j < $n; $j++) {
                    if ($i === $j) {
                        continue;
                    }
                    $try = $order;
                    $house = array_splice($try, $i, 1);
                    array_splice($try, $j, 0, $house);
                    if (($t = $cost($try)) < $bestT) {
                        [$order, $bestT, $better] = [$try, $t, true];
                    }
                }
            }
        }

        return $order;
    }
}
