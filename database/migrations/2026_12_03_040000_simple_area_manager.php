<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simple area-manager journey (owner, 3 Dec; staging first): what an area manager
 * earns from each box he delivers, and when Dawat paid him.
 * - orders.shahidar_fee_paisa: stamped when the box is delivered (AppSetting shahidar_pay:
 *   a share of the customer's delivery charge, or a fixed amount per plate).
 * - orders.shahidar_pay_settlement_id: the payout to him (Settlement kind shahidar_pay).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('shahidar_fee_paisa')->nullable()->after('delivery_fee_paisa');
            $table->foreignId('shahidar_pay_settlement_id')->nullable()->after('shahidar_settlement_id')->constrained('settlements')->nullOnDelete();
        });
        if (AppSetting::find('shahidar_pay') === null) {
            AppSetting::put('shahidar_pay', ['type' => 'percent', 'value' => 10000]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shahidar_pay_settlement_id');
            $table->dropColumn('shahidar_fee_paisa');
        });
    }
};
