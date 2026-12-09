<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F177 (owner, 9 Dec): the admin sets times for one cook or one customer; the rest follow everyone's. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kitchens', fn (Blueprint $t) => $t->json('cutoffs')->nullable());
        Schema::table('customers', fn (Blueprint $t) => $t->json('cutoffs')->nullable());
    }

    public function down(): void
    {
        Schema::table('kitchens', fn (Blueprint $t) => $t->dropColumn('cutoffs'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('cutoffs'));
    }
};
