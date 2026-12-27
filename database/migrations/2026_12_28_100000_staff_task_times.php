<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F245 (owner, 27 Dec): Jira-like times on each team task, all typed by hand —
 * the assigner sets the estimate (agreed with the person) and the due date; the person
 * writes how long it really took and when it started and ended, any time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_tasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('estimate_minutes')->nullable()->after('progress');
            $table->date('due_on')->nullable()->after('estimate_minutes');
            $table->unsignedSmallInteger('spent_minutes')->nullable()->after('due_on');
            $table->timestamp('started_at')->nullable()->after('spent_minutes');
            $table->timestamp('ended_at')->nullable()->after('started_at');
        });
    }

    public function down(): void
    {
        Schema::table('staff_tasks', function (Blueprint $table) {
            $table->dropColumn(['estimate_minutes', 'due_on', 'spent_minutes', 'started_at', 'ended_at']);
        });
    }
};
