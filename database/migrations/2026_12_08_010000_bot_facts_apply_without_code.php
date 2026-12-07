<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F168 (owner, 8 Dec): cooks and regular customers apply with just their number, no SMS code;
 * F167: the area manager's home is only today's rounds (box stock is its own tab).
 */
return new class extends Migration
{
    private const NEW = [
        ['cook', 'আবেদনে কোড লাগে না',
            'গৃহিণী হতে চাইলে dawat.cloud-এ "রান্না করে আয় করুন" চেপে মোবাইল নম্বর, নিজের নাম, রান্নাঘরের নাম, বাসার ঠিকানা আর ম্যাপে বাসার লোকেশন দিলেই আবেদন হয়ে যায় — আবেদনের সময় SMS-এর কোনো কোড লাগে না। দাওয়াত টিম সেই নম্বরে ফোন করে কথা বলে অনুমোদন দেয়। পরে অ্যাপে নিজের রান্নাঘর দেখতে "ঢুকুন" চেপে সেই নম্বর দিয়ে ঢুকতে হয়, তখন একবার SMS-এ কোড আসে।'],
        ['customer', 'আবেদনে কোড লাগে না',
            'প্রতিদিনের ঘরের খাবার (নিয়মিত লাঞ্চ/ডিনার) নিতে চাইলে dawat.cloud-এ "রোজ দুপুরের লাঞ্চ নিন" চেপে মোবাইল নম্বর, নাম, এলাকা, ঠিকানা, কোন বেলা আর কোন দিন দিলেই অনুরোধ হয়ে যায় — তখন SMS-এর কোনো কোড লাগে না। দাওয়াত টিম গৃহিণী আর এলাকা ম্যানেজার ঠিক করে সেই নম্বরে ফোন করে। পরে অ্যাপে নিজের খাবার দেখতে "ঢুকুন" চেপে সেই নম্বর দিয়ে ঢুকতে হয়, তখন একবার SMS-এ কোড আসে।'],
    ];

    private const AM_TOPIC = 'এলাকা ম্যানেজারের আজকের কাজ';

    private const AM_OLD = 'বক্সের হিসাব" পাতায় কোন গৃহিণীর কাছে কতটা খালি বক্স আছে; ৩টার কম হলে লাল সতর্কবার্তা,';

    private const AM_NEW = 'বক্সের হিসাব" পাতায় কোন গৃহিণীর কাছে কতটা খালি বক্স আছে; ৩টার কম হলে ওই ট্যাবের ওপর লাল সংখ্যা দেখায় ("আজকের কাজ"-এ আর আসে না),';

    private const AM_EXTRA = ' "আজকের কাজ"-এ যে অফিসে এখন যেতে হবে তার কার্ড সবার ওপরে ("▶ এখন এটা"); রাউন্ড শেষ হলে কার্ড ছোট হয়ে নিচে "✅ কাজ শেষ"। অন ডিমান্ড বক্স (ফিডে বিক্রি বা গ্রাহকের বাড়তি অনুরোধ) মোটা হলুদ দাগে সবার আগে দেখায় — "এটাও দিতে হবে"।';

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::NEW as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'আবেদন', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now],
            );
        }
        foreach (DB::table('bot_facts')->where('topic', self::AM_TOPIC)->get() as $f) {
            $body = str_replace(self::AM_OLD, self::AM_NEW, $f->body);
            if (! str_contains($body, '▶ এখন এটা')) {
                $body .= self::AM_EXTRA;
            }
            DB::table('bot_facts')->where('id', $f->id)->update(['body' => $body, 'updated_at' => $now]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::NEW as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        foreach (DB::table('bot_facts')->where('topic', self::AM_TOPIC)->get() as $f) {
            DB::table('bot_facts')->where('id', $f->id)->update(['body' => str_replace([self::AM_NEW, self::AM_EXTRA], [self::AM_OLD, ''], $f->body)]);
        }
        cache()->forget('bot-facts:prompt');
    }
};
