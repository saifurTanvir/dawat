<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F182 (owner, 11 Dec): one receiver per office trip. */
return new class extends Migration
{
    private const NEW = [
        ['customer', 'অফিসে কে খাবার বুঝে নেন',
            'অফিসের প্রতি ট্রিপের (সর্বোচ্চ ১০ প্লেট) সব বক্স একজন বুঝে নেন — অফিস কীভাবে চায় সেটা দাওয়াত টিম ফোনে ঠিক করে: (১) অফিসের কেউ (যেমন পিয়ন) নেবেন, কোনো টাকা লাগবে না — এটাই সাধারণ; (২) অফিসের কেউ নেবেন আর দাওয়াত তাঁকে টাকা দেবে — সেই টাকা ট্রিপের সবার দামে অল্প করে যোগ হয়; (৩) দলের একজন নেবেন, তিনি বক্সে ছাড় পান (সাধারণত ২০%) — ছাড়টা ট্রিপের বাকিদের মধ্যে ভাগ হয়; (৪) দলের একজন নেবেন, ছাড় ছাড়া। যিনি নেন, কোড তাঁর কাছেই যায়। রিসিভার হতে চাইলে দাওয়াত টিমকে বলুন।'],
        ['shahidar', 'ট্রিপের রিসিভার আর রাইডার',
            'প্রতি অফিস কার্ডে "বুঝে নেবেন" — সেই ট্রিপের রিসিভার; শুধু তাঁকেই ফোন করবেন। "রিসিভার / রাইডার বদলান"-এ অফিস কীভাবে নেবে (অফিসের কেউ বিনা টাকায় — সাধারণ, অফিসের কেউ দাওয়াতের টাকায়, দলের একজন ছাড়ে, দলের একজন ছাড় ছাড়া) আর কে নেবেন ঠিক করুন — গ্রাহকদের ফোন করে যিনি রাজি হন। দলের কেউ একবার রিসিভার হলে পরের দিনগুলোতে তাঁর ট্রিপে তিনিই হন। রিসিভার না থাকলে কার্ডে লাল লেখা আসে। একই জায়গায় ট্রিপটা এলাকার অন্য ডেলিভারি ম্যানকে দেওয়া যায় (রওনার আগে); ভাড়া তিনিই পান।'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::NEW as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'ডেলিভারি', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::NEW as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
