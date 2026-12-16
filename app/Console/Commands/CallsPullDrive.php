<?php

namespace App\Console\Commands;

use App\Services\Calls\DriveRecordings;
use Illuminate\Console\Command;

/** F202: bring new call recordings in from the Google Drive folder. */
class CallsPullDrive extends Command
{
    protected $signature = 'calls:pull-drive';

    protected $description = 'Download new call recordings from the shared Google Drive folder';

    public function handle(DriveRecordings $drive): int
    {
        if (! DriveRecordings::configured()) {
            $this->warn('Google Drive not connected');

            return self::SUCCESS;
        }
        $r = $drive->pull();
        $r['ok'] ? $this->info('new: '.$r['new']) : $this->error((string) $r['error']);

        return self::SUCCESS;
    }
}
