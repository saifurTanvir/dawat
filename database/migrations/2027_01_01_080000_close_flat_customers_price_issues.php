<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner (1 Jan): a flat-price customer's meal is never held up by its price — their open price alerts are closed. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('cx_issues')->where('kind', 'price')->where('status', 'open')
            ->whereIn('customer_id', DB::table('customers')->where('price_mode', '!=', 'dynamic')->select('id'))
            ->update(['status' => 'handled', 'handled_at' => now(), 'note' => 'ফ্ল্যাট দামের গ্রাহক — দামের কারণে খাবার আটকায় না', 'updated_at' => now()]);
    }

    public function down(): void {}
};
