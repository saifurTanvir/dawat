<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F185 (owner, 11 Dec): a delivery man is told on his phone when a trip is given to him. */
return new class extends Migration
{
    private const TOPIC = 'নতুন ট্রিপের নোটিফিকেশন';

    public function up(): void
    {
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'shahidar', 'topic' => self::TOPIC],
            ['feature' => 'F185', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => now(), 'updated_at' => now(),
                'body' => 'অপারেশন হেড কোনো ট্রিপ (অফিসের ট্রিপ বা বাসার বক্স) আপনাকে দিলে সাথে সাথে ফোনে নোটিফিকেশন যায়, আর অ্যাপের ঘণ্টায় (🔔) লেখা থাকে: কোন অফিস বা বাসা, কোন বেলা, কত প্লেট আর কয়টা গৃহিণীর বাসা থেকে তুলবেন। নোটিফিকেশনে চাপলে এলাকা ম্যানেজারের অ্যাপ খোলে, সেখানে ট্রিপের কার্ড থাকে। আগে আপনার ছিল এমন ট্রিপ অন্য কাউকে দিলে "ট্রিপ বদলেছে" নোটিফিকেশন যায় — তখন সেই ট্রিপে আর যেতে হবে না।'],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
