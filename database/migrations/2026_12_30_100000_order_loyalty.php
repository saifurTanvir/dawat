<?php

use App\Models\Order;
use App\Services\Loyalty\Loyalty;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// F253 (owner, 30 Dec): 10 points for every meal that arrives, and every 5th meal ৳10/20/30/40 off.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_no')->nullable()->after('offer_paisa');       // this person's n-th meal since the start
            $table->unsignedInteger('loyalty_paisa')->default(0)->after('loyalty_no');     // part of offer_paisa that is the 5th-meal discount
            $table->unsignedSmallInteger('loyalty_points')->default(0)->after('loyalty_paisa'); // 10 once it arrives
        });

        // Number the boxes already made from the start day (today's and tomorrow's).
        $since = Loyalty::start();
        $owners = Order::whereDate('service_date', '>=', $since)->with('customer:id,user_id')->get(['id', 'customer_id', 'buyer_id'])
            ->map(fn ($o) => $o->customer?->user_id ?? $o->buyer_id)->filter()->unique();
        foreach ($owners as $uid) {
            Loyalty::renumber((int) $uid);
        }
        Order::whereDate('service_date', '>=', $since)->whereNotNull('loyalty_no')->where('status', 'delivered')
            ->update(['loyalty_points' => Loyalty::POINTS_PER_MEAL]);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['loyalty_no', 'loyalty_paisa', 'loyalty_points']));
    }
};
