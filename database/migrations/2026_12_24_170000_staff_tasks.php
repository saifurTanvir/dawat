<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Owner (24 Dec): the team's daily tasks — given each morning, updated through the day, unfinished ones carried to the next day.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('title', 500);
            $table->text('details')->nullable();
            $table->string('status', 20)->default('todo');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('note')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('carried_from_id')->nullable()->constrained('staff_tasks')->nullOnDelete();
            $table->date('first_day');
            $table->timestamp('carried_at')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->timestamps();
            $table->index(['day', 'user_id']);
        });

        Schema::create('staff_task_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('staff_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->index(['user_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_sessions');
        Schema::dropIfExists('staff_task_updates');
        Schema::dropIfExists('staff_tasks');
    }
};
