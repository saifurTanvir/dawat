<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F179 (owner, 10 Dec): an office's boxes go in trips of at most N plates (one
 * drop per trip), and each trip's fare — base + km + houses, between min and max —
 * is shared by its plates and earned by the rider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('office_drops', function (Blueprint $t) {
            $t->unsignedTinyInteger('trip')->default(1)->after('meal_slot');
        });
        Schema::table('office_drops', function (Blueprint $t) {
            $t->index('company_id', 'office_drops_company_idx');
            $t->dropUnique(['company_id', 'service_date', 'meal_slot']);
            $t->unique(['company_id', 'service_date', 'meal_slot', 'trip']);
        });

        Schema::create('trip_fares', function (Blueprint $t) {
            $t->id();
            $t->foreignId('office_drop_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('shahidar_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedSmallInteger('plates');
            $t->unsignedSmallInteger('stops');
            $t->unsignedInteger('first_leg_m')->nullable();
            $t->unsignedInteger('route_m');
            $t->unsignedInteger('raw_paisa');
            $t->unsignedInteger('fare_paisa');
            $t->unsignedInteger('per_plate_paisa');
            $t->string('distance_source', 10);
            $t->json('detail')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_fares');
        Schema::table('office_drops', function (Blueprint $t) {
            $t->dropUnique(['company_id', 'service_date', 'meal_slot', 'trip']);
            $t->unique(['company_id', 'service_date', 'meal_slot']);
            $t->dropIndex('office_drops_company_idx');
            $t->dropColumn('trip');
        });
    }
};
