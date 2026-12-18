<?php

namespace App\Console\Commands;

use App\Models\CallRecording;
use App\Services\Calls\DriveRecordings;
use App\Services\Calls\Transcriber;
use Illuminate\Console\Command;

/** F200: turn waiting call recordings into text, one by one, until the night window ends. */
class CallsTranscribe extends Command
{
    protected $signature = 'calls:transcribe {--until=06:00 : Stop starting new files after this Dhaka time} {--limit=200} {--retry-failed : Put failed recordings back in the queue first}';

    protected $description = 'Transcribe waiting call recordings with the on-server speech model';

    public function handle(Transcriber $t): int
    {
        if (! Transcriber::ready()) {
            $this->warn('speech model not on this server yet');

            return self::SUCCESS;
        }
        if ($this->option('retry-failed')) {
            $n = CallRecording::where('status', 'failed')->update(['status' => 'waiting', 'error' => null]);
            $this->info("back in the queue: $n");
        }
        [$h, $m] = array_map('intval', explode(':', (string) $this->option('until')));
        $stop = now('Asia/Dhaka')->setTime($h, $m);
        if ($stop->isPast()) {
            $stop->addDay();
        }
        $done = 0;
        while ($done < (int) $this->option('limit') && now('Asia/Dhaka')->lt($stop)) {
            $rec = CallRecording::where('status', 'waiting')->orderBy('id')->first();
            if (! $rec) {
                break;
            }
            $ok = $t->transcribe($rec);
            $this->line(($ok ? 'done ' : 'failed ').$rec->id.' ('.($rec->fresh()->seconds ?? '?').' s audio, '.($rec->fresh()->took_seconds ?? '?').' s work)');
            $done++;
        }
        $this->info("transcribed $done");
        if ($done > 0 && DriveRecordings::configured()) { // F205: the morning report reads them from Drive
            $r = app(DriveRecordings::class)->pushTranscripts();
            $this->line($r['ok'] ? "drive text file: {$r['calls']} calls" : 'drive text file: '.$r['error']);
        }

        return self::SUCCESS;
    }
}
