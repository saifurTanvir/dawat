<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner (22 Dec): a price-list row can be made of calculator dishes; its price then follows the market prices. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_guides', function (Blueprint $t) {
            $t->json('dish_ids')->nullable()->after('price_paisa');
        });
    }

    public function down(): void
    {
        Schema::table('price_guides', fn (Blueprint $t) => $t->dropColumn('dish_ids'));
    }
};
