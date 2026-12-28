<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F251 (owner, 29 Dec): each team task is a ticket with a number (T-123) and a link to copy, like
 * Jira; anyone on it can comment — also after it is closed. Comments sit on the ticket's first day
 * (the task it was carried from), so a carried task keeps one thread.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_task_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['staff_task_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_task_comments');
    }
};
