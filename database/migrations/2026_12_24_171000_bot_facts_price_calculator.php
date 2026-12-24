<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (24 Dec): customers can see how a plate's price is made at dawat.cloud/calculator.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'দামের ক্যালকুলেটর', 'খাবারের দাম কত হবে দেখতে dawat.cloud/calculator খুলুন — প্লেটে কী কী থাকবে বেছে নিলে আজকের বাজারদরে দাম কীভাবে হয় ভেঙে দেখায়: রান্নার খরচ, গৃহিণীর পরিশ্রম ও দাওয়াতের সেবা, খাবারের বক্সে গ্রাহকের ভাগ (বক্সের দামের একটা অংশ, বাকিটা গৃহিণী দেন), আর নিজের এলাকার ডেলিভারি চার্জ — সব মিলিয়ে মোট কত। এটা আনুমানিক; প্রতিটা গৃহিণী নিজের দাম ঠিক করেন, তাই আসল দাম একটু কম-বেশি হতে পারে।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F236', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
