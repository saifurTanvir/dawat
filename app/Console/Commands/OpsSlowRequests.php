<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** F199: read-only summary of storage/logs/slow-*.log for the ops workflow. */
class OpsSlowRequests extends Command
{
    protected $signature = 'ops:slow-requests {--hours=24 : Look back this many hours}';

    protected $description = 'Summarise requests slower than 2 s (route, count, worst time, DB share, slowest SQL)';

    public function handle(): int
    {
        $since = now()->subHours((int) $this->option('hours'));
        $rows = collect(glob(storage_path('logs/slow-*.log')) ?: [])
            ->flatMap(fn ($f) => file($f, FILE_IGNORE_NEW_LINES) ?: [])
            ->map(function ($line) {
                if (! preg_match('/^\[([^\]]+)\][^{]*(\{.*\})/', $line, $m)) {
                    return null;
                }
                $d = json_decode($m[2], true);

                return is_array($d) ? $d + ['at' => Carbon::parse($m[1])] : null;
            })
            ->filter(fn ($r) => $r && $r['at']->gte($since));

        $this->line('slow requests since '.$since->timezone('Asia/Dhaka')->format('d M H:i').' Dhaka: '.$rows->count());
        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }
        $this->line('-- by hour (Dhaka)');
        $rows->groupBy(fn ($r) => $r['at']->timezone('Asia/Dhaka')->format('d H:00'))->sortKeys()
            ->each(fn ($g, $h) => $this->line("$h  {$g->count()}  worst ".$g->max('ms').' ms'));
        $this->line('-- by page');
        $rows->groupBy(fn ($r) => ($r['route'] ?? '-').($r['livewire'] ? ' ['.$r['livewire'].']' : ''))
            ->sortByDesc(fn ($g) => $g->count())->take(15)
            ->each(fn ($g, $k) => $this->line(sprintf('%3d× %s  median %d ms, worst %d ms, db %d%%, queries ~%d, mem %d MB',
                $g->count(), $k, $g->median('ms'), $g->max('ms'),
                $g->sum('ms') ? 100 * $g->sum('db_ms') / $g->sum('ms') : 0, $g->avg('queries'), $g->max('mem_mb'))));
        $this->line('-- slowest SQL seen');
        $rows->flatMap(fn ($r) => $r['top'] ?? [])->sortByDesc(0)->unique(1)->take(8)
            ->each(fn ($q) => $this->line($q[0].' ms  '.$q[1]));

        return self::SUCCESS;
    }
}
