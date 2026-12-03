<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Simple customer journey (owner, 3 Dec): what the bot tells regular customers (and cooks about their notes). */
return new class extends Migration
{
    private const FEATURE = 'সহজ গ্রাহক জার্নি';

    private const FACTS = [
        ['customer', 'কাল খাবার নেবেন কিনা', 'নিয়মিত গ্রাহকের অ্যাপের প্রথম পাতা "আজকের খাবার"-এ কালকের প্রতি বেলার (দুপুর/রাত) জন্য "নেব" বা "নেব না" চাপা যায় — আগের দিন রাত ১২টা পর্যন্ত। কিছু না চাপলে খাবার আসে। চাপলে একবার নিশ্চিত করতে বলে। আজকের খাবার বন্ধ করতে হলে আগের রাত ১২টার মধ্যে জানাতে হয়; সকালে আর বন্ধ করা যায় না।'],
        ['customer', 'গ্রাহকের সেটিংস', 'সেটিংস পাতায়: কোন কোন বারে খাবার নেবেন (বারের বদল পরের দিন থেকে চালু হয়), কী খান না আর কী পছন্দ (যেমন ঝাল কম) — এটা গৃহিণী রান্নার আগে দেখেন, আপনার নাম ছাড়া। আর সামনের ১৪ দিনের যেকোনো দিন পুরো দিনের (দুই বেলা) খাবার বন্ধ করা যায়, আগের রাত ১২টার মধ্যে। ঠিকানা, বেলা বা প্লেট বদলাতে এলাকা ম্যানেজার বা দাওয়াত টিমকে বলুন।'],
        ['customer', 'গ্রাহকের টাকার হিসাব', '"টাকার হিসাব" পাতায় যে খাবার পেয়েছেন তার তালিকা আর মোট টাকা। এলাকা ম্যানেজার বা দাওয়াত টিম টাকা পাওয়ার কথা লিখলে তবেই সেই লাইনে "টাকা দিয়েছি" চাপা যায় — এক এক করে বা "সব টাকা একসাথে দিয়েছি"। চাপলে "দেওয়া টাকা" পাতায় মাস ধরে জমা থাকে। ভুল করে চাপলে ১০ মিনিটের মধ্যে ফেরানো যায়।'],
        ['cook', 'গ্রাহকের পছন্দ-অপছন্দ', 'গৃহিণীর "আজকের কাজ" পাতায় প্রতি বেলার "কী রান্না করবেন" ঘরের পাশে "গ্রাহকের পছন্দ-অপছন্দ" লিংক থাকে (যদি কোনো গ্রাহক কিছু লিখে থাকেন)। চাপলে দেখা যায় কে কী খান না আর কী পছন্দ করেন — নাম ছাড়া।'],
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
