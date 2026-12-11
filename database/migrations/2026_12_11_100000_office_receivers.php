<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F182 (owner, 11 Dec): each office trip is handed to one receiver. How an office receives is
 * agreed on the phone: one of the team for a discount, one of the team for nothing, someone
 * of the office for nothing (the default), or someone of the office whom Dawat pays. A
 * receiver's discount, or the pay, is shared by the rest of the trip's plates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->string('receive_mode', 20)->default('office_free');
            $t->string('receiver_name', 60)->nullable();
            $t->string('receiver_phone', 11)->nullable();
        });
        Schema::table('customers', function (Blueprint $t) {
            $t->boolean('is_receiver')->default(false);
        });
        Schema::table('office_drops', function (Blueprint $t) {
            $t->foreignId('receiver_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->text('code')->nullable(); // encrypted: sent again to a receiver chosen later
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->integer('receiver_paisa')->default(0)->after('delivery_fee_paisa');
        });
        Schema::table('trip_fares', function (Blueprint $t) {
            $t->string('receive_mode', 20)->nullable();
            $t->foreignId('receiver_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->unsignedInteger('receiver_pay_paisa')->default(0);
            $t->timestamp('receiver_paid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trip_fares', function (Blueprint $t) {
            $t->dropConstrainedForeignId('receiver_customer_id');
            $t->dropColumn(['receive_mode', 'receiver_pay_paisa', 'receiver_paid_at']);
        });
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('receiver_paisa'));
        Schema::table('office_drops', function (Blueprint $t) {
            $t->dropConstrainedForeignId('receiver_customer_id');
            $t->dropColumn('code');
        });
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('is_receiver'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['receive_mode', 'receiver_name', 'receiver_phone']));
    }
};
