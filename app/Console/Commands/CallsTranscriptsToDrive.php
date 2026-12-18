<?php

namespace App\Console\Commands;

use App\Services\Calls\DriveRecordings;
use Illuminate\Console\Command;

/** F205: rewrite call-transcripts.txt in the recordings folder (the morning CX report reads it). */
class CallsTranscriptsToDrive extends Command
{
    protected $signature = 'calls:transcripts-to-drive {--days=7}';

    protected $description = 'Write the last days\' call transcripts into the Drive text file';

    public function handle(DriveRecordings $drive): int
    {
        if (! DriveRecordings::configured()) {
            $this->warn('Google Drive not connected');

            return self::SUCCESS;
        }
        $r = $drive->pushTranscripts((int) $this->option('days'));
        $r['ok'] ? $this->info("written: {$r['calls']} calls") : $this->error((string) $r['error']);

        return self::SUCCESS;
    }
}
