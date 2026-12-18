<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F222 (owner, 19 Dec): a box's money changed after someone was already paid for it — the old
 * payment stays as it was and the difference waits here. + Dawat owes them, − they owe Dawat.
 * A cook's or rider's comes with their next payout; a customer's is settled by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_adjustments', function (Blueprint $t) {
            $t->id();
            $t->string('party', 10); // kitchen | rider | customer
            $t->unsignedBigInteger('party_id');
            $t->bigInteger('amount_paisa');
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reason', 255);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('settlement_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('settled_at')->nullable();
            $t->string('method', 10)->nullable();
            $t->string('trx_ref', 80)->nullable();
            $t->json('proof')->nullable();
            $t->timestamps();
            $t->index(['party', 'party_id', 'settled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_adjustments');
    }
};
