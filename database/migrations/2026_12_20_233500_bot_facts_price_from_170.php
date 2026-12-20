<?php

use App\Models\BotFact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Owner, 20 Dec: everywhere customers are told the price, it starts at ৳170 (the box share
 * from F215 is now inside the plate price). The bot says the same: any "১১০/১২০/১৩০ টাকা থেকে"
 * becomes "১৭০ টাকা থেকে", and the old "সাধারণত X থেকে Y টাকা (যেমন …)" range is dropped for it.
 * Cooks' facts are about their own price, so they stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('bot_facts')->whereIn('audience', ['customer', 'all'])->get(['id', 'body']);
        foreach ($rows as $row) {
            $body = preg_replace('/সাধারণত [০-৯]+ থেকে [০-৯]+ টাকা(?: \([^)]*\))?/u', 'সাধারণত ১৭০ টাকা থেকে', $row->body);
            $body = preg_replace('/(?:১১০|১২০|১৩০|১৪৫) টাকা থেকে/u', '১৭০ টাকা থেকে', $body);
            $body = str_replace('দাম প্লেটপ্রতি ১৭০ টাকা থেকে, সাধারণত ১৭০ টাকা থেকে', 'দাম প্লেটপ্রতি ১৭০ টাকা থেকে', $body);
            if ($body !== $row->body) {
                DB::table('bot_facts')->where('id', $row->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
        Cache::forget(BotFact::CACHE);
    }

    public function down(): void {}
};
