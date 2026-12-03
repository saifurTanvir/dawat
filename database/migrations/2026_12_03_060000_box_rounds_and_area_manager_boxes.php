<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 3 Dec (one-time boxes):
 * - box_rounds / box_round_stops: the area manager takes boxes round his cooks,
 *   following the map, and comes back.
 * - area_manager_boxes: boxes Dawat gave each area manager (entered by the admin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('box_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shahidar_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('per_cook');
            $table->decimal('start_lat', 9, 6)->nullable();
            $table->decimal('start_lng', 9, 6)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::create('box_round_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('box_round_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->unsignedSmallInteger('boxes');
            $table->unsignedSmallInteger('given')->nullable();
            $table->foreignId('box_supply_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
        });
        Schema::create('area_manager_boxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shahidar_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('boxes');
            $table->string('note', 200)->nullable();
            $table->foreignId('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('given_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('area_manager_boxes');
        Schema::dropIfExists('box_round_stops');
        Schema::dropIfExists('box_rounds');
    }
};
