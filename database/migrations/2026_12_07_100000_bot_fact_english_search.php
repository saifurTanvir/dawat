<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F152 (owner, 7 Dec): area and food search in the app also works in English letters. */
return new class extends Migration
{
    private const TOPIC = 'ইংরেজি অক্ষরে খোঁজা';

    public function up(): void
    {
        $now = now();
        DB::table('bot_facts')->insert([
            'audience' => 'customer',
            'feature' => 'F152',
            'topic' => self::TOPIC,
            'body' => 'অ্যাপে এলাকা বা খাবার খোঁজার সময় বাংলায় না লিখে ইংরেজি অক্ষরেও লেখা যায় — যেমন "badda" লিখলে বাড্ডা, "khichuri" লিখলে খিচুড়ি, রান্নাঘরের নাম "rahima" লিখলে রহিমার রান্নাঘর আসবে। নামের শুরু থেকে লিখতে হয়।',
            'is_active' => true,
            'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
