<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Simple area-manager journey (owner, 3 Dec): what the bot tells area managers. */
return new class extends Migration
{
    private const FEATURE = 'সহজ এলাকা ম্যানেজার জার্নি';

    private const FACTS = [
        ['shahidar', 'এলাকা ম্যানেজারের আজকের কাজ', 'এলাকা ম্যানেজারের অ্যাপে ৪টা পাতা: আজকের কাজ, হাতের টাকা, আমার আয়, আমার মানুষ। "আজকের কাজ"-এ ওপরে এক চাপে এখনকার সব বক্সের স্টিকার প্রিন্ট হয় (প্রিন্টের পর ছোট "আবার প্রিন্ট করুন" লিংক); যে গৃহিণী খাবার পাঠাননি তাঁর নাম লাল করে, পাশে কল আর "এঁর হয়ে পাঠান"। দুপুর/রাত বেছে প্রতিটা অফিসের কার্ডে "রাউন্ড শুরু করুন" — বাড়ি বাড়ি বক্স তুলে অফিসে দেওয়া; স্টিকার স্ক্যান করতে হয় না, শুধু লাগিয়ে দেওয়া। বাড়ির ডেলিভারিতে: বক্স তুলেছি → গ্রাহকের ৪ অঙ্কের কোড দিয়ে "বক্স দিয়ে দিয়েছি", টাকা পেলে "টাকা পেয়েছি"। সন্ধ্যায় অফিসের কার্ডে "খালি বক্স ফেরত দিন"।'],
        ['shahidar', 'এলাকা ম্যানেজারের টাকা', '"হাতের টাকা" পাতায় দাওয়াতে কত জমা দেবেন (গ্রাহকের কাছ থেকে পাওয়া টাকা বাদ গৃহিণীদের দেওয়া টাকা), কোন গৃহিণীকে কত দিতে হবে আর "টাকা দিয়েছি" বোতাম, আর দাওয়াতে জমা দেওয়ার ইতিহাস মাস ধরে। "আমার আয়" পাতায় দুই লাইন: মোট কত পাবেন আর মোট কত পেয়েছেন — চাপলে দিন ধরে কোন গ্রাহকের বক্সে কত আয়। প্রতিটা বক্স পৌঁছে দিলে আয় হয় (অ্যাডমিন ঠিক করেন: ডেলিভারি চার্জের ভাগ বা প্রতি প্লেট নির্দিষ্ট টাকা); আয় দেন দাওয়াত টিম।'],
        ['shahidar', 'এলাকা ম্যানেজারের মানুষ', '"আমার মানুষ" পাতায় তাঁর গৃহিণী আর গ্রাহকের তালিকা, কল বোতামসহ; কাল কতটা বক্স আর কে খাবেন না; গ্রাহকের পছন্দ-অপছন্দ; আর কোনো গৃহিণী ফোনে জানালে "এঁর হয়ে আজকের খাবার পাঠান" — গৃহিণীর নিজের মতো ফর্ম: কী রান্না, দাম, ছবি (সকাল ১০টা পর্যন্ত)।'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        DB::table('bot_facts')->where('feature', self::FEATURE)->delete();
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->insert([
                'audience' => $audience, 'feature' => self::FEATURE, 'topic' => $topic, 'body' => $body,
                'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('feature', self::FEATURE)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
