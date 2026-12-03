<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simple cook journey (owner, 3 Dec; staging first):
 * - kitchen_serve_days: "কাল খাবার দেবেন?" — set 3pm–midnight the day before; a day
 *   with no row carries the last answer (first time: yes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_serve_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->boolean('serving');
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['kitchen_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_serve_days');
    }
};
