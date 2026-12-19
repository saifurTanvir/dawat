<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F225 (owner, 19 Dec): a meal held up by its price is followed up by Dawat's customer service, not the area manager. */
return new class extends Migration
{
    private const FACTS = [
        ['customer', 'দাম আপনার সীমার বেশি হলে', 'কোনো দিনের খাবারের দাম আপনার ঠিক করা সর্বোচ্চ দামের বেশি হলে আগের রাতে জানিয়ে দেওয়া হয়, আর দাওয়াতের গ্রাহক সেবা থেকে আপনাকে ফোন করা হতে পারে — অফার, অন্য গৃহিণীর খাবার বা সীমা বদলানোর কথা বলতে। সকালে দাম নিয়ে প্রশ্ন এলে অ্যাপে "নেব" বা "নেব না" জানান; সময়মতো উত্তর না দিলে সেদিনের বক্স বাতিল হয়।'],
        ['shahidar', 'দাম বেশি হলে কে ফোন করবে', 'কোনো গ্রাহকের খাবারের দাম তাঁর সীমার বেশি হলে এখন দাওয়াতের গ্রাহক সেবা (Customer Experience) তাঁকে ফোন করে ঠিক করে; আপনাকে আর জিজ্ঞেস করতে হবে না। গ্রাহক রাজি হলে বক্স আপনার আজকের তালিকায় চলে আসবে।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F225', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => $body, 'created_at' => now(), 'updated_at' => now()],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::FACTS as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
