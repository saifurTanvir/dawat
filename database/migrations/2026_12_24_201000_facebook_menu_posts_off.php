<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * F239 (owner, 24 Dec): the daily Facebook menu post drafts are switched off. An admin can turn
 * them back on from "ফেসবুক মেনু পোস্ট" — the times and the rest are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->set(false);
    }

    public function down(): void
    {
        $this->set(true);
    }

    private function set(bool $on): void
    {
        $row = DB::table('app_settings')->where('key', 'fb_menu')->first();
        $value = $row ? (array) json_decode($row->value, true) : [];
        $value['enabled'] = $on;
        if (! $on) {
            $value['auto_publish'] = false;
        }
        DB::table('app_settings')->updateOrInsert(['key' => 'fb_menu'], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);
        Cache::forget('app-setting:fb_menu');
    }
};
