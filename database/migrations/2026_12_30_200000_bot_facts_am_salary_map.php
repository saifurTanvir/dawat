<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F259 (owner, 30 Dec): area managers are on a monthly salary by default (then no "আমার আয়" page),
 * no "বক্সের হিসাব" tab, and a new "ম্যাপ সেটআপ" page — what the bot tells them.
 */
return new class extends Migration
{
    private const FEATURE = 'এলাকা ম্যানেজারের বেতন ও ম্যাপ সেটআপ';

    private const PAGES_OLD = '৫টা পাতা: আজকের কাজ, বক্সের হিসাব, হাতের টাকা, আমার আয়, আমার মানুষ।';

    private const PAGES_NEW = 'পাতাগুলো: আজকের কাজ, হাতের টাকা, আমার মানুষ, ম্যাপ সেটআপ (প্রতি পার্সেলে আয় হলে "আমার আয়"-ও)। "বক্সের হিসাব" ট্যাব আর নেই।';

    private const MONEY = '"হাতের টাকা" পাতায় দাওয়াতে কত জমা দেবেন (গ্রাহকের কাছ থেকে পাওয়া টাকা বাদ গৃহিণীদের দেওয়া টাকা), কোন গৃহিণীকে কত দিতে হবে আর "টাকা দিয়েছি" বোতাম, আর দাওয়াতে জমা দেওয়ার ইতিহাস মাস ধরে। এলাকা ম্যানেজার সাধারণত মাসিক বেতনে কাজ করেন — তখন বক্সপ্রতি আলাদা আয় নেই, অ্যাপে "আমার আয়" পাতাও দেখায় না; বেতনের কথা দাওয়াত টিমের সাথে। অ্যাডমিন প্রতি পার্সেলে আয় চালু করলে (ডেলিভারি চার্জের ভাগ বা প্রতি প্লেট নির্দিষ্ট টাকা) "আমার আয়" পাতা আসে: মোট কত পাবেন আর মোট কত পেয়েছেন, দিন ধরে কোন গ্রাহকের বক্সে কত।';

    private const MAP = '"ম্যাপ সেটআপ" পাতায় নিজের আর নিজের এলাকার গ্রাহক ও গৃহিণীদের তালিকা — কার বাসার ম্যাপ পিন আছে, কার নেই (নাম বা ফোন দিয়ে খোঁজা যায়)। বাসার গেটে দাঁড়িয়ে "📍 এখানে পিন বসান" চাপলে ফোনের লোকেশন নেয়; তারপর "আপনি কি এখন ঠিক ওনার বাসার গেটে আছেন?" জিজ্ঞেস করে, "হ্যাঁ, বসান" চাপলে তবেই পিন রাখা হয় (আগের পিন থাকলে বদলে যায়)। লোকেশন ±১০০ মিটারের বেশি এদিক-ওদিক হলে নেয় না — খোলা জায়গায় গিয়ে আবার চাপতে হয়। ফোনের Location চালু আর অ্যাপকে লোকেশনের অনুমতি দেওয়া লাগে।';

    public function up(): void
    {
        $now = now();
        foreach (DB::table('bot_facts')->where('audience', 'shahidar')->get() as $f) {
            $body = str_replace(self::PAGES_OLD, self::PAGES_NEW, $f->body);
            // The box-stock sentence goes with its tab.
            $body = preg_replace('/\s*"বক্সের হিসাব" পাতায় [^।]*।/u', '', $body);
            if ($body !== $f->body) {
                DB::table('bot_facts')->where('id', $f->id)->update(['body' => $body, 'updated_at' => $now]);
            }
        }
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'এলাকা ম্যানেজারের টাকা')
            ->update(['body' => self::MONEY, 'updated_at' => $now]);
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'shahidar', 'topic' => 'ম্যাপ সেটআপ'],
            ['feature' => self::FEATURE, 'body' => self::MAP, 'is_active' => true, 'sort_order' => $sort + 10, 'created_at' => $now, 'updated_at' => $now],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'ম্যাপ সেটআপ')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
