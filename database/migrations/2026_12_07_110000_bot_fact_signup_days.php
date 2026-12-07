<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F153 (owner, 7 Dec): signing up in the app, no meal day is chosen until the customer taps one. */
return new class extends Migration
{
    private const TOPIC = 'অ্যাপে নিবন্ধনের সময় দিন বাছা';

    public function up(): void
    {
        $now = now();
        DB::table('bot_facts')->insert([
            'audience' => 'customer',
            'feature' => 'F153',
            'topic' => self::TOPIC,
            'body' => 'অ্যাপে নিয়মিত গ্রাহক হওয়ার ফর্মে "কোন দিন" অংশে আগে থেকে কোনো দিন বাছাই থাকে না। যে যে দিন খাবার লাগবে, সেই দিনগুলোতে চাপ দিতে হয় — বাছাই করা দিনে ✓ চিহ্ন আসে, আর নিচে লেখা ওঠে "আপনি … খাবার পাবেন"। সব দিন চাইলে "সব দিন বাছুন" চাপলেই হয়। একটাও দিন না বাছলে ফর্ম জমা হয় না।',
            'is_active' => true,
            'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
