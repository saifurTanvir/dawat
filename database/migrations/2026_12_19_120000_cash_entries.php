<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F220 (owner, 18 Dec): Dawat's own cash box. What comes in from riders, bills and payouts is
 * read from the money already recorded; this table holds only what the admin writes by hand —
 * expenses (ads, boxes, rent), other income, the opening balance — and counts of the cash in hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_entries', function (Blueprint $t) {
            $t->id();
            $t->date('on');
            $t->string('kind', 12);       // expense | income | opening | count
            $t->string('category', 30)->nullable();
            $t->string('method', 10)->default('cash'); // cash | bkash
            $t->bigInteger('amount_paisa');
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['on', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_entries');
    }
};
