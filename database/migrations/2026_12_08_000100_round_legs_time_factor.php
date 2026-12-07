<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F162: the time factor a leg's road estimate was made with, so a new factor is suggested from empty-road times. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('round_legs', function (Blueprint $table) {
            $table->decimal('time_factor', 4, 2)->nullable()->after('road_source');
        });
    }

    public function down(): void
    {
        Schema::table('round_legs', function (Blueprint $table) {
            $table->dropColumn('time_factor');
        });
    }
};
