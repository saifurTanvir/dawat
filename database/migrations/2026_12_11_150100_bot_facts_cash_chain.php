<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F186 (owner, 11 Dec): cash rider → Operation Head → Dawat; Dawat pays cooks itself; names on boxes; the cook hears of her pickup. */
return new class extends Migration
{
    private const FACTS = [
        ['shahidar', 'নগদ টাকা কাকে দেবেন', 'গ্রাহকের কাছ থেকে নেওয়া নগদ টাকা অপারেশন হেডকে দেবেন। দিয়ে অ্যাপে "হাতের টাকা" পাতায় "… দিলাম" চাপবেন। অপারেশন হেড গুনে "বুঝে পেয়েছি" চাপলে তবেই টাকা আপনার হাত থেকে কমে; উনি "পাইনি" বললে টাকা আপনার হাতেই ধরা থাকে — তখন ফোন করে মিলিয়ে নিন। অপারেশন হেড পরে সেই টাকা দাওয়াতকে দেন।'],
        ['shahidar', 'গৃহিণীকে টাকা দেওয়া', 'এখন রাইডার গৃহিণীকে টাকা দেন না। গৃহিণীর পাওনা দাওয়াত নিজে বিকাশে বা হাতে দেয়।'],
        ['shahidar', 'বক্সে গ্রাহকের নাম লেখা', 'গৃহিণীর বাসায় বক্স নেওয়ার সময় অ্যাপে দেখানো তালিকা থেকে প্রতিটা বক্সে গ্রাহকের নাম আর ফোন নম্বর লিখে নিন, যাতে অফিসে কোনটা কার বোঝা যায়। দাম বক্সে লিখতে হয় না — দাম সিস্টেমে থাকে।'],
        ['cook', 'বক্স নেওয়ার পর খবর', 'রাইডার আপনার বক্স নিয়ে গেলেই ফোনে খবর যায়: কয়টা বক্স, কে নিলেন, আর এই বক্সগুলোর জন্য আপনি কত পাবেন। আপনার টাকা দাওয়াত বিকাশে বা হাতে দেয়; দিলে আবার খবর যায়, আর অ্যাপের "পাওয়া টাকা" পাতায় লেখা থাকে। বক্সে আপনি খাবারের নাম (মেনু) লিখে দেবেন।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F186', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => $body, 'created_at' => now(), 'updated_at' => now()],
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
