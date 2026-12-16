<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * F199 (owner, 16 Dec — "admin was slow last evening"): every web/API request that takes
 * longer than 2 seconds is written to storage/logs/slow-*.log — which page (route name,
 * path with numbers masked), how long, how many DB queries and how long they took, the
 * three slowest queries (SQL only, never the values), memory, and the user's role.
 * No request data, no ids, no phone numbers.
 */
class LogSlowRequests
{
    public const THRESHOLD_MS = 2000;

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $queries = 0;
        $dbMs = 0.0;
        $slowest = [];
        DB::listen(function (QueryExecuted $q) use (&$queries, &$dbMs, &$slowest) {
            $queries++;
            $dbMs += $q->time;
            $slowest[] = [$q->time, $q->sql];
            if (count($slowest) > 20) {
                usort($slowest, fn ($a, $b) => $b[0] <=> $a[0]);
                $slowest = array_slice($slowest, 0, 3);
            }
        });

        $response = $next($request);

        $ms = (microtime(true) - $start) * 1000;
        if ($ms >= (int) config('logging.slow_ms', self::THRESHOLD_MS)) {
            usort($slowest, fn ($a, $b) => $b[0] <=> $a[0]);
            Log::channel('slow')->warning('slow', [
                'ms' => (int) $ms,
                'route' => $request->route()?->getName() ?? '-',
                'path' => self::mask($request->path()),
                'method' => $request->method(),
                'livewire' => $request->is('livewire/*') ? self::livewireName($request) : null,
                'status' => $response->getStatusCode(),
                'queries' => $queries,
                'db_ms' => (int) $dbMs,
                'top' => array_map(fn ($s) => [(int) $s[0], mb_substr(self::mask($s[1]), 0, 220)], array_slice($slowest, 0, 3)),
                'mem_mb' => (int) (memory_get_peak_usage(true) / 1048576),
                'role' => $request->user()?->getRoleNames()->first() ?? ($request->user() ? 'user' : 'guest'),
            ]);
        }

        return $response;
    }

    public static function mask(string $s): string
    {
        return (string) preg_replace(['/\d{2,}/', "/'[^']*'/"], ['#', "'?'"], $s);
    }

    /** Which Livewire component (a Filament page or table) the update was for. */
    private static function livewireName(Request $request): ?string
    {
        $names = collect((array) $request->input('components'))
            ->map(fn ($c) => json_decode((string) ($c['snapshot'] ?? ''), true)['memo']['name'] ?? null)
            ->filter()->unique()->values()->all();

        return $names ? mb_substr(implode(',', $names), 0, 200) : null;
    }
}
