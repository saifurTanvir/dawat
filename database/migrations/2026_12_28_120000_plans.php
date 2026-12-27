<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F247 (owner, 28 Dec): Dawat's plans — a goal, dates, who leads it, and its steps (each with a date
 * and a person; a step can go to that person's team tasks). Seen by admins and the plan's people.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('goal')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('draft');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('plan_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('title', 500);
            $table->date('due_on')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('estimate_minutes')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->foreignId('staff_task_id')->nullable()->constrained('staff_tasks')->nullOnDelete();
            $table->timestamps();
            $table->index('due_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_steps');
        Schema::dropIfExists('plans');
    }
};
