<?php

namespace App\Console\Commands;

use App\Services\Regular\TempCook;
use Illuminate\Console\Command;

/** Owner (20 Dec): temporary cooks start and end on their days (App\Services\Regular\TempCook). */
class TempCookTick extends Command
{
    protected $signature = 'pairings:temp';

    protected $description = 'Start and end temporary cooks that are due';

    public function handle(TempCook $temps): int
    {
        $this->info('switched '.$temps->tick());

        return self::SUCCESS;
    }
}
