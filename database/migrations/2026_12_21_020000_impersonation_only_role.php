<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner (21 Dec): a team member who is also an area manager can be viewed as an area manager only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('impersonations', fn (Blueprint $t) => $t->string('only_role', 20)->nullable()->after('actor_role'));
    }

    public function down(): void
    {
        Schema::table('impersonations', fn (Blueprint $t) => $t->dropColumn('only_role'));
    }
};
