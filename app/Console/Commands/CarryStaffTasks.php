<?php

namespace App\Console\Commands;

use App\Services\Staff\StaffTasks;
use Illuminate\Console\Command;

/** Owner (24 Dec): just after midnight, yesterday's unfinished tasks go onto today's list. */
class CarryStaffTasks extends Command
{
    protected $signature = 'staff-tasks:carry';

    protected $description = 'Carry unfinished team tasks onto today';

    public function handle(): int
    {
        $this->info(StaffTasks::carryForward().' task(s) carried');

        return self::SUCCESS;
    }
}
