<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F177 (owner, 9 Dec): the admin can give one cook or one customer their own times. */
return new class extends Migration
{
    private const NEW = [
        ['cook', 'নিজের আলাদা সময়',
            'সময়গুলো (কালকের রান্নার কথা পাঠানোর শেষ সময়, "কাল খাবার দেবেন?" বদলানোর সময়, "খাবার তৈরি"-র সময়, সকালে পোস্টের সময় ইত্যাদি) সবার জন্য এক। তবে দাওয়াত টিম চাইলে কোনো একজন গৃহিণীর জন্য আলাদা সময় ঠিক করে দিতে পারে — তখন ওনার অ্যাপে আর ফোনের বার্তায় ওনার নিজের সময়টাই দেখায় আর সেটাই চলে। আলাদা সময় দরকার হলে দাওয়াত টিমকে বলুন।'],
        ['customer', 'নিজের আলাদা সময়',
            '"কাল খাবেন?" জানানোর শেষ সময়, কত দিন আগে ছুটি দেওয়া যায় আর দাম সীমার বেশি হলে উত্তরের সময় সবার জন্য এক। তবে দাওয়াত টিম চাইলে কোনো একজন গ্রাহকের জন্য আলাদা সময় ঠিক করে দিতে পারে — তখন ওনার অ্যাপে ওনার নিজের সময়টাই দেখায় আর সেটাই চলে। দরকার হলে দাওয়াত টিমকে বলুন।'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::NEW as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'সময়সীমা', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now],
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
