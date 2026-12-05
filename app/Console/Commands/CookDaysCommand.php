<?php

namespace App\Console\Commands;

use App\Services\Kitchens\CookDay;
use App\Services\Regular\CustomerDay;
use Illuminate\Console\Command;

/**
 * The simple cook journey's clock (Asia/Dhaka):
 *   00:01  apply  — cooks who said "no" for today: their customers are told; and customers'
 *                   changes for today take effect, cooks and area managers hear who is not eating
 *   09:00  remind — "আজ কী রান্না করবেন?" to cooks who have not sent it  (admin's time: Cutoffs menu_reminder)
 *   10:00  close  — meals still without a post go out as "আজকের ঘরের খাবার"  (admin's time: Cutoffs menu_until)
 */
class CookDaysCommand extends Command
{
    protected $signature = 'cook-days {step : apply | remind | close}';

    protected $description = 'Simple cook journey: apply days off, remind about menus, post unsent menus';

    public function handle(CookDay $day): int
    {
        $n = match ($this->argument('step')) {
            'apply' => $day->applyDaysOff() + app(CustomerDay::class)->applyMidnight(),
            'remind' => $day->remind(),
            'close' => $day->closeMenus(),
            default => null,
        };
        if ($n === null) {
            $this->error('step must be apply, remind or close');

            return self::INVALID;
        }
        $this->info("done: {$n}");

        return self::SUCCESS;
    }
}
