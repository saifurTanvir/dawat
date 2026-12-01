<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F134: every leg of an office round as it really went — what the straight line
 * and the road router said it would take, and how long it took — so the round
 * planner can be watched and tuned (ROUND_TIME_FACTOR). No coordinates kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('round_legs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_stop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shahidar_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // pickup | return
            $table->string('from', 10); // start | house
            $table->unsignedInteger('straight_s')->nullable();
            $table->unsignedInteger('road_s')->nullable();
            $table->string('road_source', 10)->nullable(); // osrm | cache | straight (router down)
            $table->unsignedInteger('actual_s');
            $table->boolean('cook_late')->default(false); // she asked for more time: waiting is in actual_s
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('round_legs');
    }
};
