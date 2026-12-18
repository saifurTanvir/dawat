<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F210 (owner, 18 Dec): the cook's app opens on "এখন" (only the job at hand); the whole day is "আজ".
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'cook', 'topic' => 'গৃহিণীর অ্যাপের পাতা'],
            ['feature' => 'F210', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => now(), 'updated_at' => now(),
                'body' => 'গৃহিণীর অ্যাপে ছয়টা পাতা: এখন, টাকার হিসাব, পাওয়া টাকা, আজ, দাম হিসাব আর সেটিংস। অ্যাপ খুললে "এখন" পাতা আসে — সেখানে শুধু এই মুহূর্তের কাজটা থাকে: খাবার তৈরির সময় হলে "✅ খাবার তৈরি" বোতাম, আর কালকের খাবার ও দাম পাঠানোর সময় হলে (এখনো না পাঠালে) সেই ফর্ম। কোনো কাজ না থাকলে লেখা থাকে "এখন আপনার কোনো কাজ নেই", সাথে পরের কাজ কখন। দিনের সব কিছু — আজকের বেলা, "কাল খাবার দেবেন?" হ্যাঁ/না, আশেপাশের সবার জন্য পোস্ট — "আজ" পাতায় থাকে। প্রতিটা বেলার রঙিন হেডার: দুপুর হলুদ, রাত নীল।'],
        );
        // The old lines named "আজকের কাজ" as the first page.
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'গৃহিণীর সেটিংস')->update(['body' => DB::raw("REPLACE(body, 'আজকের কাজ, টাকার হিসাব, পাওয়া টাকা', 'এখন, টাকার হিসাব, পাওয়া টাকা, আজ, দাম হিসাব')"), 'updated_at' => now()]);
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'কাল খাবার দেবেন কিনা')->update(['body' => DB::raw("REPLACE(body, 'প্রথম পাতা \"আজকের কাজ\"-এ', '\"আজ\" পাতায়')"), 'updated_at' => now()]);
        DB::table('bot_facts')->where('body', 'like', '%"আজকের কাজ" পাতার নিচে%')->update(['body' => DB::raw("REPLACE(body, '\"আজকের কাজ\" পাতার নিচে', '\"আজ\" পাতার নিচে')"), 'updated_at' => now()]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'গৃহিণীর অ্যাপের পাতা')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
