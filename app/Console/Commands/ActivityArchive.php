<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Support\Activity;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** F201: move activity lines older than N days into monthly gzip blobs (activity_log_archives). */
class ActivityArchive extends Command
{
    protected $signature = 'activity:archive {--days=180}';

    protected $description = 'Archive old activity-log lines into compressed monthly blobs';

    public function handle(): int
    {
        $cut = now()->subDays((int) $this->option('days'));
        $moved = 0;
        $was = Activity::$off;
        Activity::$off = true;
        try {
            $this->archive($cut, $moved);
        } finally {
            Activity::$off = $was; // F222: a long-running worker keeps logging afterwards
        }
        $this->info("archived $moved");

        return self::SUCCESS;
    }

    private function archive(CarbonInterface $cut, int &$moved): void
    {
        ActivityLog::where('created_at', '<', $cut)->orderBy('id')->chunkById(2000, function ($rows) use (&$moved) {
            DB::transaction(function () use ($rows, &$moved) {
                foreach ($rows->groupBy(fn ($r) => $r->created_at->format('Y-m')) as $month => $group) {
                    $lines = $group->map(fn ($r) => json_encode($r->getAttributes(), JSON_UNESCAPED_UNICODE))->implode("\n");
                    DB::table('activity_log_archives')->insert([
                        'month' => $month, 'rows' => $group->count(), 'data' => gzencode($lines, 9), 'created_at' => now(),
                    ]);
                }
                ActivityLog::whereIn('id', $rows->pluck('id'))->delete();
                $moved += $rows->count();
            });
        });
    }
}
