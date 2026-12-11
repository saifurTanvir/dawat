<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F180 (owner, 11 Dec): a home box and a one-off order are trips of their own (at least ৳100). */
return new class extends Migration
{
    private const NEW = [
        ['customer', 'বাসায় ডেলিভারির খরচ',
            'বাসায় বা একবারের অর্ডারে পৌঁছে দেওয়ার খরচ বক্স ধরে: গৃহিণীর বাড়ি থেকে আপনার কাছে রাস্তার দূরত্ব অনুযায়ী, কমপক্ষে ১০০ টাকা — বক্সের সব প্লেটে সমান ভাগ হয়ে দামের মধ্যেই থাকে। তাই এক প্লেট নিলে দাম বেশি দেখায়, একসাথে বেশি প্লেট নিলে প্রতি প্লেটে কম। নিজে গিয়ে নিলে শুধু গৃহিণীর দাম। অফিসে একসাথে অনেকে নিলে সবচেয়ে কম পড়ে।'],
        ['shahidar', 'বাসার বক্সের আয়',
            'বাসার গ্রাহক বা একবারের অর্ডারের একেকটা বক্স একেকটা ট্রিপ: বেস ৳৬০ + গৃহিণীর বাড়ি থেকে গ্রাহকের কাছে রাস্তার প্রতি কিলোমিটার ৳২০ + ৳৫, কমপক্ষে ৳১০০, সর্বোচ্চ ৳২২০ — বক্স পৌঁছে দিলে পুরোটা আপনার আয়। গ্রাহকের পিন না থাকলে দূরত্ব ধরা যায় না, তখন ৳১০০।'],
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
