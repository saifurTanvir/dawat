<?php

namespace Tests\Unit;

use App\Services\Routing\RouteOrder;
use PHPUnit\Framework\TestCase;

/** F132: the whole round, not just the nearest next house. */
class RouteOrderTest extends TestCase
{
    /** Houses on a line (km), 1 km = 240 s; the office at $office km. */
    private function line(array $at, ?float $start, ?float $office): array
    {
        $s = fn (float $a, float $b) => (int) round(abs($a - $b) * 240);

        return [
            array_map(fn ($a) => array_map(fn ($b) => $s($a, $b), $at), $at),
            array_map(fn ($b) => $start === null ? null : $s($start, $b), $at),
            array_map(fn ($a) => $office === null ? null : $s($a, $office), $at),
        ];
    }

    public function test_it_does_not_zigzag_where_the_nearest_next_would(): void
    {
        // He stands at 0; houses at +1, -1.2 and +3 (km); the office at +4.
        // Nearest next: +1, -1.2, +3, office = 1 + 2.2 + 4.2 + 1 = 8.4 km (back and forth).
        // Whole round: -1.2, +1, +3, office = 1.2 + 2.2 + 2 + 1 = 6.4 km.
        [$t, $from, $to] = $this->line([1, -1.2, 3], 0, 4);
        $order = RouteOrder::best($t, $from, $to, [0, 0, 0], 0, 0);

        $this->assertSame([1, 0, 2], $order);
        $this->assertSame((int) round(6.4 * 240), RouteOrder::finish($order, $t, $from, $to, [0, 0, 0], 0, 0));
    }

    public function test_exact_matches_trying_every_order_by_hand(): void
    {
        mt_srand(7);
        for ($case = 0; $case < 25; $case++) {
            $n = mt_rand(2, 7);
            $pts = array_map(fn () => [mt_rand(0, 4000), mt_rand(0, 4000)], range(1, $n));
            $d = fn ($a, $b) => (int) round(hypot($a[0] - $b[0], $a[1] - $b[1]) / 4);
            $t = array_map(fn ($a) => array_map(fn ($b) => $d($a, $b), $pts), $pts);
            $here = [mt_rand(0, 4000), mt_rand(0, 4000)];
            $office = [mt_rand(0, 4000), mt_rand(0, 4000)];
            $from = array_map(fn ($b) => $d($here, $b), $pts);
            $to = array_map(fn ($a) => $d($a, $office), $pts);
            $ready = array_map(fn () => mt_rand(0, 3) ? 0 : mt_rand(0, 900), $pts);

            $best = PHP_INT_MAX;
            foreach ($this->orders(range(0, $n - 1)) as $o) {
                $best = min($best, RouteOrder::finish($o, $t, $from, $to, $ready, 0, 300));
            }
            $got = RouteOrder::finish(RouteOrder::best($t, $from, $to, $ready, 0, 300), $t, $from, $to, $ready, 0, 300);
            $this->assertSame($best, $got, "case {$case}");
        }
    }

    public function test_a_house_not_ready_yet_is_counted_waiting(): void
    {
        // Two houses equally near; the first one is ready only in 20 minutes: go to the other first.
        [$t, $from, $to] = $this->line([1, 1.1], 0, 2);
        $this->assertSame([1, 0], RouteOrder::best($t, $from, $to, [1200, 0], 0, 300));
    }

    public function test_big_rounds_are_never_worse_than_nearest_next_and_stay_quick(): void
    {
        mt_srand(11);
        $pts = array_map(fn () => [mt_rand(0, 5000), mt_rand(0, 5000)], range(1, 18));
        $d = fn ($a, $b) => (int) round(hypot($a[0] - $b[0], $a[1] - $b[1]) / 4);
        $t = array_map(fn ($a) => array_map(fn ($b) => $d($a, $b), $pts), $pts);
        $from = array_map(fn ($b) => $d([0, 0], $b), $pts);
        $to = array_map(fn ($a) => $d($a, [5000, 5000]), $pts);
        $ready = array_fill(0, 18, 0);

        $started = microtime(true);
        $order = RouteOrder::best($t, $from, $to, $ready, 0, 300);
        $this->assertLessThan(3.0, microtime(true) - $started);
        $this->assertCount(18, array_unique($order));

        // Nearest next, by hand.
        $left = range(0, 17);
        $greedy = [];
        $pos = null;
        while ($left) {
            usort($left, fn ($a, $b) => ($pos === null ? $from[$a] : $t[$pos][$a]) <=> ($pos === null ? $from[$b] : $t[$pos][$b]));
            $greedy[] = $pos = array_shift($left);
        }
        $this->assertLessThanOrEqual(
            RouteOrder::finish($greedy, $t, $from, $to, $ready, 0, 300),
            RouteOrder::finish($order, $t, $from, $to, $ready, 0, 300),
        );
    }

    public function test_exact_size_runs_fast(): void
    {
        mt_srand(3);
        $n = RouteOrder::EXACT_MAX;
        $pts = array_map(fn () => [mt_rand(0, 5000), mt_rand(0, 5000)], range(1, $n));
        $d = fn ($a, $b) => (int) round(hypot($a[0] - $b[0], $a[1] - $b[1]) / 4);
        $t = array_map(fn ($a) => array_map(fn ($b) => $d($a, $b), $pts), $pts);
        $started = microtime(true);
        RouteOrder::best($t, array_fill(0, $n, null), array_map(fn ($a) => $d($a, [0, 0]), $pts), array_fill(0, $n, 0), 0, 300);
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    /** @return iterable<list<int>> */
    private function orders(array $items): iterable
    {
        if (count($items) <= 1) {
            yield $items;

            return;
        }
        foreach ($items as $i => $x) {
            $rest = $items;
            unset($rest[$i]);
            foreach ($this->orders(array_values($rest)) as $o) {
                yield [$x, ...$o];
            }
        }
    }
}
