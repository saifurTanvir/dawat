<?php

namespace App\Console\Commands;

use App\Services\Facebook\MenuPosts;
use Illuminate\Console\Command;

/** F193: at each meal's set time, prepare the Facebook menu post (and send it when set to). */
class FacebookMenuTick extends Command
{
    protected $signature = 'facebook:menu-tick';

    protected $description = 'Prepare the day\'s menu post for the Facebook Page at the set times';

    public function handle(MenuPosts $posts): int
    {
        $n = $posts->tick();
        if ($n > 0) {
            $this->info("menu posts prepared: {$n}");
        }

        return self::SUCCESS;
    }
}
