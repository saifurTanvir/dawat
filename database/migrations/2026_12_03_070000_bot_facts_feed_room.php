<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner, 3 Dec: a cook's feed posts only from plates left over her regular customers. */
return new class extends Migration
{
    private const FEATURE = 'সবার জন্য পোস্টের সীমা';

    public function up(): void
    {
        DB::table('bot_facts')->where('feature', self::FEATURE)->delete();
        DB::table('bot_facts')->insert([
            'audience' => 'cook', 'feature' => self::FEATURE, 'topic' => 'আশেপাশের সবার জন্য পোস্ট',
            'body' => 'প্রতিটা গৃহিণী প্রতি বেলায় একটা নির্দিষ্ট সংখ্যক প্লেট দেন (সাধারণত ১, দাওয়াত টিম ২–৩ করতে পারে)। আগে নিয়মিত গ্রাহক, তারপর যা বাকি থাকে শুধু সেটুকু "আজকের দাওয়াত"-এ আশেপাশের সবার জন্য দেওয়া যায়। যে বেলায় নিয়মিত গ্রাহক নেই, "আজকের কাজ" পাতার নিচে "আশেপাশের সবার জন্য পোস্ট"-এ খাবার, দাম, প্লেট আর ছবি দিয়ে পোস্ট করা যায়; নিয়মিত গ্রাহক থাকলে আর সীমা বাকি থাকলে "কী রান্না করবেন" ফর্মে "বাড়তি প্লেট" ঘরে দেওয়া যায়। সীমা পুরো নিয়মিত গ্রাহকে ভরা থাকলে পোস্ট দেওয়া যায় না — অ্যাপ সেটা পরিষ্কার করে বলে; সীমা বাড়াতে দাওয়াত টিমকে বলতে হয়।',
            'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('feature', self::FEATURE)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
