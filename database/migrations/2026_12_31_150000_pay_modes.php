<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F262 (owner, 31 Dec): two ways of paying for each side.
 * - customers: a flat price per plate (default, ৳200, everything inside) or the worked-out price as before
 * - kitchens: a cook who doesn't name her price gets a flat amount per plate (default ৳120), nothing taken off
 * - users: an area manager is on a monthly salary (default) or paid per parcel
 * - orders.flat_paisa: what makes a flat customer's box come to exactly their price (may be below zero)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('price_mode', 10)->default('flat')->after('max_price_paisa');
            $table->unsignedInteger('flat_price_paisa')->default(20000)->after('price_mode');
        });
        Schema::table('kitchens', function (Blueprint $table) {
            $table->unsignedInteger('cook_pay_paisa')->nullable()->default(12000)->after('sets_price');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('am_pay', 10)->nullable();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->integer('flat_paisa')->default(0)->after('box_customer_paisa');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('flat_paisa'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('am_pay'));
        Schema::table('kitchens', fn (Blueprint $t) => $t->dropColumn('cook_pay_paisa'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['price_mode', 'flat_price_paisa']));
    }
};
