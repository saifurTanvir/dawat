<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F222 (owner, 19 Dec): money from one page — channel, transaction number, adjustments.
return new class extends Migration
{
    private const ROWS = [
        ['cook', 'সমন্বয়', 'কোনো খাবারের টাকা দেওয়া হয়ে যাওয়ার পরে দাম বা হিসাব ঠিক করতে হলে আগের টাকা বদলানো হয় না — তফাতটা "সমন্বয়" হয়ে "টাকার হিসাব" পাতায় কারণসহ লেখা থাকে, আর পরের টাকার দিনে যোগ (দাওয়াত বেশি দেবে) বা বাদ (কম দেবে) হয়। কোনো সমন্বয় বুঝতে না পারলে দাওয়াত টিমকে জিজ্ঞেস করুন।'],
        ['cook', 'বিকাশ বা Nagad-এ টাকা', 'দাওয়াত বিকাশ, Nagad, রকেট বা ব্যাংকে টাকা দিলে নোটিফিকেশনে চ্যানেল আর লেনদেনের নম্বর (TrxID) থাকে — নিজের ফোনের মেসেজের সঙ্গে মিলিয়ে তারপর "পেয়েছি" চাপুন; না মিললে "পাইনি" চাপুন।'],
        ['customer', 'টাকার রসিদ', 'বিকাশ, Nagad, রকেট বা ব্যাংকে দাওয়াতকে টাকা দিলে লেনদেনের নম্বরটা (TrxID) এলাকা ম্যানেজার বা দাওয়াত টিমকে জানান — দাওয়াত প্রতিটা টাকার সঙ্গে নম্বরটা লিখে রাখে। দাম পরে ঠিক করা হলে বাড়তি দেওয়া টাকা দাওয়াত ফেরত দেয় বা পরের বিলে বাদ দেয়।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F222', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
