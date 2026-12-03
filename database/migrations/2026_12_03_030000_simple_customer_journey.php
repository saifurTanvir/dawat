<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simple customer journey (owner, 3 Dec; staging first):
 * - customers.food_avoid / food_prefs: "কী খান না" and "পছন্দ" in their own words; the cook reads them.
 * - customers.weekdays_next(_from): days changed in settings count from the next day (the same
 *   "tell us by midnight" rule as days off); promoted into weekdays after midnight.
 * - orders.customer_paid_at: the customer's "টাকা দিয়েছি", possible only once the area manager or
 *   the team has written that the money came (paid_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('food_avoid', 300)->nullable()->after('note');
            $table->string('food_prefs', 300)->nullable()->after('food_avoid');
            $table->json('weekdays_next')->nullable()->after('weekdays');
            $table->date('weekdays_next_from')->nullable()->after('weekdays_next');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('customer_paid_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('customer_paid_at'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['food_avoid', 'food_prefs', 'weekdays_next', 'weekdays_next_from']));
    }
};
