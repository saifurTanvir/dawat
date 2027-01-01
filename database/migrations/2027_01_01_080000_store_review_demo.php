<?php

use App\Support\StoreReview;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner (1 Jan): the review number becomes the demo cook and demo area manager too (cook and delivery apps). */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('roles')->where('name', 'shahidar')->exists()) {
            StoreReview::ensureDemo();
        }
    }

    public function down(): void {}
};
