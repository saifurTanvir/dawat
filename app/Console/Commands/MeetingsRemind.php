<?php

namespace App\Console\Commands;

use App\Services\Staff\Meetings;
use Illuminate\Console\Command;

/** F246: a push to a meeting's people about half an hour before it. */
class MeetingsRemind extends Command
{
    protected $signature = 'meetings:remind';

    protected $description = 'Remind people of a meeting about to start';

    public function handle(): int
    {
        $this->info(Meetings::remind().' reminders');

        return self::SUCCESS;
    }
}
