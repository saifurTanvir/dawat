<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F246 (owner, 28 Dec): Dawat's meetings in the admin panel — agenda, minutes, decisions, files, and
 * the to-dos that become team tasks. Only the people in a meeting see it (and admins).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('kind', 20)->default('team');
            $table->string('status', 20)->default('planned');
            $table->timestamp('starts_at');
            $table->string('place', 200)->nullable();
            $table->string('guests', 500)->nullable();
            $table->text('agenda')->nullable();
            $table->text('minutes')->nullable();
            $table->json('decisions')->nullable();
            $table->json('files')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('minutes_sent_at')->nullable();
            $table->timestamps();
            $table->index('starts_at');
        });

        Schema::create('meeting_user', function (Blueprint $table) {
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['meeting_id', 'user_id']);
        });

        Schema::create('meeting_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('title', 500);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('estimate_minutes')->nullable();
            $table->date('due_on')->nullable();
            $table->foreignId('staff_task_id')->nullable()->constrained('staff_tasks')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_actions');
        Schema::dropIfExists('meeting_user');
        Schema::dropIfExists('meetings');
    }
};
