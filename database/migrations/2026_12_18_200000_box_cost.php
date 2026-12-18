<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F215 (owner, 18 Dec): the food box costs money — shared between customer and cook, fixed on each box. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('box_customer_paisa')->default(0)->after('food_paisa');
            $table->unsignedInteger('box_cook_paisa')->default(0)->after('box_customer_paisa');
        });
        Schema::table('settlements', function (Blueprint $table) {
            $table->unsignedInteger('box_paisa')->default(0)->after('delivery_paisa');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['box_customer_paisa', 'box_cook_paisa']));
        Schema::table('settlements', fn (Blueprint $t) => $t->dropColumn('box_paisa'));
    }
};
