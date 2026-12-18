<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F217 (owner, 18 Dec): how an offer shows in the apps, so the bot can explain it.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'অফার কোথায় দেখা যায়', 'দাওয়াত কোনো খাবারে অফার দিলে অ্যাপে যেখানেই ওই খাবারের দাম দেখায় (আজকের খাবার, আগামীকালের খাবার, টাকার হিসাব, দেওয়া টাকা, অর্ডার, বিল), সেখানে আগের দাম লাল দাগে কাটা থাকে, পাশে ছাড়ের পরের দাম, আর নিচে "🎁 অফার: ৳… ছাড়"। এলাকা ম্যানেজার ছাড়ের পরের টাকাই নেবেন। SMS-এও লেখা থাকে "(অফারে ৳… ছাড়)"।'],
        ['cook', 'অফার কোথায় দেখা যায়', 'দাওয়াত কোনো গৃহিণীকে অফার দিলে (যেমন কয়েক দিনের জন্য দাওয়াতের ফি মাফ), অ্যাপের "এখন", "আজ", "টাকার হিসাব" আর "দাম হিসাব" পাতার ওপরে সবুজ বাক্সে লেখা থাকে, যেমন "🎁 অফার · ১৮ ডিসে – ২৪ ডিসে: দাওয়াতের ফি মাফ"। টাকার হিসাবে দাওয়াতের ভাগ লাল দাগে কাটা থাকে, আর "আপনি পাবেন" টাকা ততটা বেশি দেখায়। গ্রাহকের ছাড় গৃহিণীর টাকা কমায় না — সেটা দাওয়াত দেয়।'],
        ['shahidar', 'অফারের বক্সে টাকা নেওয়া', 'কোনো বক্সে অফার থাকলে বক্সের কার্ডে আগের দাম লাল দাগে কাটা থাকে আর পাশে নতুন দাম — গ্রাহকের কাছ থেকে নতুন (কম) দামটাই নেবেন। গৃহিণী আর এলাকা ম্যানেজারের পাওনা আগের মতোই থাকে।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F217', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::ROWS as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
