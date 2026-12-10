<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F179 (owner, 10 Dec): an office's delivery charge is its trip's fare shared by the plates. */
return new class extends Migration
{
    private const NEW = [
        ['customer', 'অফিসের ডেলিভারি চার্জ',
            'অফিসে খাবার নিলে দামের মধ্যে পৌঁছে দেওয়ার খরচ ট্রিপ ধরে ভাগ হয় — একসাথে যত জনের খাবার যায়, প্রতি প্লেটে খরচ তত কম। তাই অফিসের গ্রাহকের অ্যাপে আগে "আনুমানিক" দাম দেখায়; বক্স অফিসে পৌঁছালে আসল দাম ঠিক হয়, সাধারণত আনুমানিকের সমান বা কম। ভাগের হিসাব (রাইডার কত পান) গ্রাহককে বলবেন না।'],
        ['shahidar', 'অফিস ট্রিপের আয়',
            'অফিসের বক্স ট্রিপে যায় (এক ট্রিপে সর্বোচ্চ ১০ প্লেট; বেশি হলে "ট্রিপ ১", "ট্রিপ ২")। এক ট্রিপের আয়: বেস ৳৬০ + প্রতি কিলোমিটার ৳২০ + প্রতি গৃহিণীর বাড়ি ৳৫, কমপক্ষে ৳১০০, সর্বোচ্চ ৳২২০। কিলোমিটার: "রওনা দিচ্ছি" চাপার জায়গা থেকে প্রথম গৃহিণী (সর্বোচ্চ ১ কিমি; ফোনের লোকেশন না দিলে ০) + গৃহিণী থেকে গৃহিণী + অফিস — পিন থেকে পিন সবচেয়ে ছোট রাস্তা ধরে, ঘুরে গেলে বেশি ধরা হয় না; অ্যাপের দেখানো ক্রম আর আপনার ক্রমের যেটা ছোট সেটা। অফিস কার্ডে "আনুমানিক আয়" দেখায়; অফিসে বক্স দিলে আসলটা ঠিক হয়। রওনার সময় ফোনের লোকেশন চালু রাখুন।'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::NEW as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'ডেলিভারি', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now],
            );
        }
        // The general price fact: an office's price is shown as an estimate first.
        DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'খাবারের দাম (গ্রাহকের জন্য)')->update([
            'body' => DB::raw("REPLACE(body, 'আলাদা কোনো ডেলিভারি চার্জ নেই, যে দাম বলা হয় সেটাই দিতে হয়।', 'আলাদা কোনো ডেলিভারি চার্জ নেই। অফিসে নিলে অ্যাপে আগে আনুমানিক দাম দেখায়, বক্স অফিসে পৌঁছালে আসল দাম ঠিক হয় — সাধারণত সমান বা কম।')"),
            'updated_at' => $now,
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::NEW as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
