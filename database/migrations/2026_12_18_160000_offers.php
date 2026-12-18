<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F211 (owner, 18 Dec): offers an admin makes (customer: x% off the food, y% off the delivery;
 * cook: z% of Dawat's fee waived) and puts on one meal. The box's own money stays as it was —
 * the cook's price, the real delivery fare (the rider and the Operation Head are paid on it) —
 * and what Dawat gives is kept apart: offer_paisa (taken off the customer's total, ≤ 0) and
 * cook_offer_paisa (Dawat's fee the cook keeps), so each offer's cost can be counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->unsignedTinyInteger('food_pct')->default(0);
            $t->unsignedTinyInteger('delivery_pct')->default(0);
            $t->unsignedTinyInteger('cook_fee_pct')->default(0);
            $t->boolean('active')->default(true);
            $t->string('note', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('offer_id')->nullable()->after('receiver_paisa')->constrained('offers')->nullOnDelete();
            $t->integer('offer_paisa')->default(0)->after('offer_id');
            $t->unsignedInteger('cook_offer_paisa')->default(0)->after('offer_paisa');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('offer_id');
            $t->dropColumn(['offer_paisa', 'cook_offer_paisa']);
        });
        Schema::dropIfExists('offers');
    }
};
