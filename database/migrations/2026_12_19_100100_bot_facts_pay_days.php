<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F219 (owner, 18 Dec): money moves only on each person's own day.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'বিলের দিন', 'সাপ্তাহিক বা মাসিক বিলের গ্রাহকের নিজের একটা বিলের দিন থাকে — সাপ্তাহিকে একটা বার (না বললে শনিবার), মাসিকে মাসের একটা তারিখ (না বললে ১ তারিখ)। সেদিন সকালে আগের দিন পর্যন্ত খাওয়া সব খাবারের বিল হয়, আর শুধু সেদিনই এলাকা ম্যানেজার বিলের টাকা নেন। অ্যাপের "বিল ও বাকি"-তে লেখা থাকে "পরের বিল: …"। বিলের দিন বদলাতে চাইলে দাওয়াত টিমকে বলুন। দিন পার হয়ে গেলে দাওয়াত টিম ফোন করে কবে দেবেন জেনে নেয়।'],
        ['cook', 'টাকা নেওয়ার দিন', 'গৃহিণী টাকা নিতে পারেন প্রতিদিন, সপ্তাহে একদিন (একটা বার বেছে), বা মাসে একদিন (১ থেকে ২৮-এর মধ্যে একটা তারিখ) — অ্যাপে "কখন নেবেন বদলান" থেকে। দাওয়াত সেই দিনেই টাকা দেয়, নগদে বা বিকাশে। "টাকার হিসাব" পাতায় লেখা থাকে "পরের টাকা: …"; প্রতিটা খাবারের "টাকা বুঝে পেয়েছি" শুধু টাকার দিনে চাপা যায়, আর দাওয়াত টাকা দিলে পুরো টাকার জন্য একবার "পেয়েছি" বা "পাইনি" চাপবেন।'],
        ['shahidar', 'বিলের টাকা নেওয়া', 'সাপ্তাহিক বা মাসিক বিলের গ্রাহকের বক্সে টাকা নেবেন না ("বিলে যোগ হবে")। শুধু তাঁর বিলের দিনে "আজকের কাজ"-এর ওপরে "আজ বিলের টাকা নিন" ঘরে নাম আসে — পুরো বিলের টাকা নগদে পেলে "বিলের ৳… পেয়েছি" চাপবেন, টাকাটা আপনার হাতের টাকায় যোগ হবে, দাওয়াতে জমা দেবেন। সেদিন না পেলে পরদিন আর দেখাবে না; দাওয়াত টিম ফোন করবে।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F219', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
