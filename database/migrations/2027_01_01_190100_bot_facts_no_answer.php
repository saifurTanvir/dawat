<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F266 (owner, 1 Jan 2027): what the bot tells about saying nothing by night, and about SMS. */
return new class extends Migration
{
    private const FEATURE = 'রাতে না জানালে কী হয়';

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        $rows = [
            ['customer', 'কাল খাবার নেবেন কিনা — না জানালে',
                '৩ জানুয়ারি ২০২৭-এর খাবার থেকে: আগের রাতে অ্যাপের "আজকের খাবার" পাতায় কালকের প্রতিটা বেলার জন্য "নেব" চাপতে হয় (রাত ১২টার মধ্যে, যে সময় অ্যাপে লেখা থাকে)। "নেব" না চাপলে কাল সেই বেলার খাবার যায় না, আর রাত ১২টার পর অ্যাপে নোটিফিকেশন আসে। কোনো কোনো গ্রাহকের জন্য দাওয়াত উল্টো নিয়ম দিতে পারে — তখন না জানালেও খাবার যায়; অ্যাপে যা লেখা থাকে সেটাই তাঁর নিয়ম। ভুলে গেলে পরদিন এলাকা ম্যানেজার বা দাওয়াতকে ফোন করলে তাঁরা ব্যবস্থা করতে পারেন।'],
            ['cook', 'রাতে মেনু না দিলে',
                '৩ জানুয়ারি ২০২৭-এর খাবার থেকে: আগের রাতে সময়ের মধ্যে কালকের মেনু না দিলে কাল সেই বেলা আপনার গ্রাহকদের খাবার যায় না — আপনি আর গ্রাহকরা নোটিফিকেশন পান। কোনো কোনো গৃহিণীর জন্য দাওয়াত উল্টো নিয়ম দিতে পারে: মেনু না দিলে আগের দিনের মেনু আর দামই আবার যায়, তখন সেটাই রাঁধতে হয়।'],
            ['all', 'SMS',
                '১ জানুয়ারি ২০২৭ থেকে দাওয়াত শুধু লগইনের কোড আর নম্বর যাচাইয়ের কোড SMS-এ পাঠায়। বক্স বুক, মেনু, রাউন্ড — সব খবর অ্যাপের নোটিফিকেশনে আসে, তাই ফোনে অ্যাপের নোটিফিকেশন চালু রাখতে বলুন।'],
        ];
        foreach ($rows as $i => [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic],
                ['feature' => self::FEATURE, 'body' => $body, 'is_active' => true, 'sort_order' => $sort + 10 * ($i + 1), 'created_at' => $now, 'updated_at' => $now]);
        }
        // The old line "না বললে খাবার আসবে" no longer holds for most customers.
        foreach (DB::table('bot_facts')->where('audience', 'customer')->get() as $f) {
            $body = str_replace(['না বললে খাবার আসবে', 'কিছু না চাপলে খাবার আসবে'], ['না বললে কী হয়, "কাল খাবার নেবেন কিনা — না জানালে" দেখুন', '"নেব" চাপতে হয় (নিচে দেখুন)'], $f->body);
            if ($body !== $f->body) {
                DB::table('bot_facts')->where('id', $f->id)->update(['body' => $body, 'updated_at' => $now]);
            }
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('feature', self::FEATURE)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
