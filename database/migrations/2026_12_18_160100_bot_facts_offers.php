<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F211 (owner, 18 Dec): offers an admin puts on a meal — customer pays less, the cook keeps Dawat's fee. */
return new class extends Migration
{
    private const FACTS = [
        ['customer', 'অফার আর ছাড়', 'দাওয়াত মাঝে মাঝে কোনো বেলার খাবারে অফার দেয় — যেমন খাবারে অর্ধেক দাম বা ডেলিভারি ফ্রি। অফার শুধু দাওয়াতের টিম দেয়; অফার থাকলে ওই বক্সের দাম অ্যাপে কম দেখাবে, আপনি সেটুকুই দেবেন। নিজে থেকে অফার চাওয়ার কোনো ফর্ম নেই — জানতে চাইলে টিমের সাথে কথা বলুন।'],
        ['cook', 'অফারের বক্সে আপনার টাকা', 'গ্রাহক অফারে কম দামে খাবার পেলেও আপনি আপনার পুরো দামই পাবেন — ছাড়টা দাওয়াত দেয়। কোনো অফারে দাওয়াত আপনার কাছ থেকে ফি (যেমন ৳১৫) নাও নিতে পারে; তখন আপনি ওই বক্সে বেশি পাবেন, অ্যাপের "পাওয়া টাকা" পাতায় দেখা যাবে।'],
        ['shahidar', 'অফারের বক্সে টাকা নেওয়া', 'অফার দেওয়া বক্সে গ্রাহকের কাছ থেকে অ্যাপে দেখানো (কমানো) টাকাই নেবেন। আপনার ভাড়া আগের মতোই পুরো ডেলিভারি চার্জের হিসাবে হবে — ছাড়টা দাওয়াত দেয়।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F211', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => $body, 'created_at' => now(), 'updated_at' => now()],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::FACTS as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
