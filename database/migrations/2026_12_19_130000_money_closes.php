<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F221 (owner, 18 Dec): a closed account — every night at 10, every Saturday night for the week
 * (Sunday–Saturday), and on the last night of the month. Its numbers are frozen here with the Excel
 * file; a later change to a box of that period shows up as "বন্ধের পরে বদল".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_closes', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 8); // day | week | month
            $t->date('period_from');
            $t->date('period_to');
            $t->json('totals');
            $t->json('mismatches')->nullable();
            $t->string('file', 200)->nullable();
            $t->timestamps();
            $t->unique(['kind', 'period_from', 'period_to']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_closes');
    }
};
