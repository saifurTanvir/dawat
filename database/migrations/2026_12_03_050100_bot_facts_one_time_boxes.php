<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner, 3 Dec: one-time boxes, no return round, delivery without a code allowed — the area-manager facts say so. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->where('feature', 'সহজ এলাকা ম্যানেজার জার্নি')->delete();
        (require __DIR__.'/2026_12_03_040100_bot_facts_simple_area_manager.php')->up();
    }

    public function down(): void {}
};
