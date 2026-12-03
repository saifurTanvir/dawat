<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F145 is staging only (owner, 3 Dec 22:46) but went live by mistake. On the live
 * site only: take the price guide and its bot row away, and forget its migration so
 * it runs again if the owner ships it later. Staging and tests keep it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'কোন খাবারের সম্ভাব্য দাম কত')->delete();
        Schema::dropIfExists('price_guides');
        DB::table('migrations')->where('migration', '2026_12_03_230000_create_price_guides')->delete();
        Cache::forget('bot-facts:prompt');
    }

    public function down(): void {}
};
