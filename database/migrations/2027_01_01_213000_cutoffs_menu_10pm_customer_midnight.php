<?php

use App\Services\Settings\Cutoffs;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Owner (1 Jan 2027, 20:49): cooks send tomorrow's menu by 10pm, customers say "নেব" by 12 midnight.
 * Still set in admin → সময়সীমা; a person's own time (নিজের সময়সীমা) still wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return; // tests keep the code's defaults
        }
        $set = ['menu_until' => '22:00', 'customer_tomorrow_until' => '24:00'];
        if ((Cutoffs::all()['menu_reminder'] ?? '21:30') >= '22:00') {
            $set['menu_reminder'] = '21:30';
        }
        $problems = Cutoffs::save($set, null);
        if ($problems !== []) {
            Log::warning('cutoffs 10pm/midnight not saved', $problems);
        }
    }

    public function down(): void {}
};
