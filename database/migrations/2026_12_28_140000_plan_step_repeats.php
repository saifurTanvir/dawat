<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F250 (owner, 28 Dec): a plan's step can come every day (or chosen days, or every few days; once
 * or every few hours) as the person's team task, while the plan runs, until the step's date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_steps', function (Blueprint $table) {
            $table->string('repeat_days', 10)->default('once')->after('estimate_minutes'); // once | daily | weekdays | every
            $table->json('weekdays')->nullable()->after('repeat_days');
            $table->unsignedSmallInteger('every_days')->nullable()->after('weekdays');
            $table->string('times', 10)->default('once')->after('every_days'); // once | hourly
            $table->time('at')->nullable()->after('times');
            $table->unsignedTinyInteger('every_hours')->nullable()->after('at');
            $table->time('from')->nullable()->after('every_hours');
            $table->time('until')->nullable()->after('from');
        });
        Schema::table('staff_task_repeats', function (Blueprint $table) {
            $table->foreignId('plan_step_id')->nullable()->after('user_id')->constrained('plan_steps')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('staff_task_repeats', fn (Blueprint $table) => $table->dropConstrainedForeignId('plan_step_id'));
        Schema::table('plan_steps', fn (Blueprint $table) => $table->dropColumn(['repeat_days', 'weekdays', 'every_days', 'times', 'at', 'every_hours', 'from', 'until']));
    }
};
