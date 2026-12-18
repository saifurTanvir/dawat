<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F215 (owner, 18 Dec): the food box's cost is shared between customer and cook. */
return new class extends Migration
{
    private const FACTS = [
        ['customer', 'খাবারের বক্সের খরচ', 'দাওয়াত খাবার একটা পরিষ্কার বক্সে পৌঁছে দেয়। বক্সের খরচের একটা ভাগ খাবারের দামের সাথেই ধরা থাকে — আলাদা কোনো বক্স চার্জ নেওয়া হয় না। নিজে গৃহিণীর কাছ থেকে নিলে বক্সের খরচ লাগে না।'],
        ['cook', 'খাবারের বক্সের খরচ', 'দাওয়াত যে বক্সে খাবার পৌঁছায়, তার খরচের একটা ভাগ গৃহিণীর টাকা থেকে কাটা হয়, বাকিটা গ্রাহক দেন। দাম লেখার সময় অ্যাপে দেখা যায় প্রতি প্লেটে কত কাটা যাবে আর তিনি কত পাবেন। ক্রেতা নিজে এসে নিলে কিছু কাটা হয় না।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F215', 'is_active' => true, 'body' => $body, 'updated_at' => now()]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('feature', 'F215')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
