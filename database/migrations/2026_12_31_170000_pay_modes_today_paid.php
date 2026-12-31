<?php

use App\Models\User;
use App\Services\Money\PayModes;
use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner (31 Dec): today's boxes already paid at the old price come to the flat price too (F262). */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('roles')->where('name', Roles::ADMIN)->exists()) {
            return; // a fresh database (tests): nothing to square
        }
        $by = User::role(Roles::ADMIN)->orderBy('id')->first();
        if ($by) {
            PayModes::squarePaid('2026-12-31', $by);
        }
    }

    public function down(): void {}
};
