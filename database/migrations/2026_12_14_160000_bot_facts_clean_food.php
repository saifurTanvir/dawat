<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F191 (owner, 14 Dec): what we tell people who ask whether the food is clean and healthy. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'customer', 'topic' => 'খাবার কি পরিষ্কার ও স্বাস্থ্যকর'],
            ['feature' => 'F191', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => 'দাওয়াতের খাবার বাসার রান্না — হোটেলের বাড়তি তেল-মসলা নয়, গৃহিণীরা পরিবারের জন্য যেভাবে রাঁধেন সেভাবেই নিজের রান্নাঘরে রাঁধেন। প্রত্যেক গৃহিণীর সাথে দাওয়াত টিম কথা বলে অনুমোদন দেয়, প্রতিটি খাবারে গ্রাহকরা রিভিউ দেন, আর ২ তারা বা কম রেটিং পেলে Customer Experience টিম নিজে খোঁজ নেয়।', 'created_at' => now(), 'updated_at' => now()],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'খাবার কি পরিষ্কার ও স্বাস্থ্যকর')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
