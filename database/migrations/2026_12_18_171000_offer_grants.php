<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F213 (owner, 18 Dec): an offer given to a customer or a cook for a number of days — every box of
 * theirs on those days gets it (boxes made later too). A cook's grant only waives Dawat's fee, kept
 * on the box as cook_offer_id; a customer's sets the box's offer_id (the customer's discount).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_grants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('offer_id')->constrained('offers')->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $t->foreignId('kitchen_id')->nullable()->constrained('kitchens')->cascadeOnDelete();
            $t->date('from_date');
            $t->date('to_date');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['customer_id', 'from_date', 'to_date']);
            $t->index(['kitchen_id', 'from_date', 'to_date']);
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('cook_offer_id')->nullable()->after('cook_offer_paisa')->constrained('offers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('cook_offer_id'));
        Schema::dropIfExists('offer_grants');
    }
};
