<?php

namespace App\Console\Commands;

use App\Services\Kitchens\CookDay;
use App\Services\Regular\CustomerDay;
use Illuminate\Console\Command;

/**
 * The simple cook journey's clock (Asia/Dhaka):
 *   00:01  apply  — cooks who said "no" for today: their customers are told; and customers'
 *                   changes for today take effect, cooks and area managers hear who is not eating
 *   07:00  publish — last night's menus are posted, boxes booked (admin's time: Cutoffs menu_publish, F162)
 *   20:30  remind  — "কাল কী রান্না করবেন?" to cooks who have not sent it  (Cutoffs menu_reminder)
 *   21:00  close   — tomorrow's meals still without a menu get "আজকের ঘরের খাবার" at her last price,
 *                    and customers are told tomorrow's dish and price  (Cutoffs menu_until)
 */
class CookDaysCommand extends Command
{
    protected $signature = 'cook-days {step : apply | publish | remind | close}';

    protected $description = 'Simple cook journey: apply days off, remind about menus, post unsent menus';

    public function handle(CookDay $day): int
    {
        $n = match ($this->argument('step')) {
            'apply' => $day->applyDaysOff() + app(CustomerDay::class)->applyMidnight(),
            'remind' => $day->remind(),
            'close' => $day->closeMenus(),
            'publish' => $day->publishMenus(),
            default => null,
        };
        if ($n === null) {
            $this->error('step must be apply, publish, remind or close');

            return self::INVALID;
        }
        $this->info("done: {$n}");

        return self::SUCCESS;
    }
}
