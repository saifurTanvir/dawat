<?php

namespace App\Console\Commands;

use App\Services\Staff\StaffTasks;
use Illuminate\Console\Command;

/** F248: makes today's repeating team tasks whose time has come. */
class StaffTasksRepeat extends Command
{
    protected $signature = 'staff-tasks:repeat';

    protected $description = 'Make the repeating team tasks whose time has come';

    public function handle(): int
    {
        $this->info(StaffTasks::runRepeats().' repeating task(s) made');

        return self::SUCCESS;
    }
}
