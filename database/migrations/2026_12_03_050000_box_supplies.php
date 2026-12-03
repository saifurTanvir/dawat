<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 3 Dec: one-time boxes. The area manager leaves empty boxes with each cook;
 * every box picked up from her uses one. "বক্সের হিসাব" shows what she has left.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('box_supplies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shahidar_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('boxes');
            $table->string('note', 200)->nullable();
            $table->timestamp('given_at');
            $table->timestamps();
            $table->index(['kitchen_id', 'given_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('box_supplies');
    }
};
