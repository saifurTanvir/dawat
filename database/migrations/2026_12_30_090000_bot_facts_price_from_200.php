<?php

use App\Models\BotFact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Owner, 30 Dec (new-year campaign): no meal is under ৳200, so customers are told
 * "২০০ টাকা থেকে" everywhere. The bot's "১৭০ টাকা থেকে" becomes "২০০ টাকা থেকে".
 * Cooks' facts are about their own price, so they stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('bot_facts')->whereIn('audience', ['customer', 'all'])->get(['id', 'body']);
        foreach ($rows as $row) {
            $body = preg_replace('/(?:১১০|১২০|১৩০|১৪৫|১৭০) টাকা থেকে/u', '২০০ টাকা থেকে', $row->body);
            if ($body !== $row->body) {
                DB::table('bot_facts')->where('id', $row->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
        Cache::forget(BotFact::CACHE);
    }

    public function down(): void {}
};
