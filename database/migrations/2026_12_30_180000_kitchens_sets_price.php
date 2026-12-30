<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Owner (30 Dec): cooks send only the menu; Dawat's plate price (৳200) is used unless a cook is set to name her own.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kitchens', function (Blueprint $table) {
            $table->boolean('sets_price')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('kitchens', fn (Blueprint $table) => $table->dropColumn('sets_price'));
    }
};
