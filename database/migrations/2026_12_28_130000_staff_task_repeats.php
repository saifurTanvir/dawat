<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F248 (owner, 28 Dec): team tasks that come back by themselves — on chosen days, once or every
 * few hours; a task is either due by a date or ongoing (চলমান).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_task_repeats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 500);
            $table->text('details')->nullable();
            $table->unsignedSmallInteger('estimate_minutes')->nullable();
            $table->string('days', 10)->default('daily'); // daily | weekdays | every
            $table->json('weekdays')->nullable(); // 0 = Sunday … 6 = Saturday
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->string('times', 10)->default('once'); // once | hourly
            $table->time('at')->nullable();
            $table->unsignedTinyInteger('every_hours')->nullable();
            $table->time('from')->nullable();
            $table->time('until')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('staff_tasks', function (Blueprint $table) {
            $table->boolean('ongoing')->default(false)->after('due_on');
            $table->foreignId('repeat_id')->nullable()->after('carried_from_id')->constrained('staff_task_repeats')->nullOnDelete();
            $table->timestamp('repeat_slot')->nullable()->after('repeat_id');
            $table->unique(['repeat_id', 'repeat_slot']);
        });
    }

    public function down(): void
    {
        Schema::table('staff_tasks', function (Blueprint $table) {
            $table->dropUnique(['repeat_id', 'repeat_slot']);
            $table->dropConstrainedForeignId('repeat_id');
            $table->dropColumn(['ongoing', 'repeat_slot']);
        });
        Schema::dropIfExists('staff_task_repeats');
    }
};
