<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (20 Dec): a customer with another cook for a few days, then back.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'কয়েক দিন অন্য গৃহিণীর খাবার', 'আপনার গৃহিণী কোনো কারণে কয়েক দিন রান্না করতে না পারলে দাওয়াত টিম সেই দিনগুলোর জন্য অন্য একজন গৃহিণী ঠিক করে দিতে পারে — নোটিফিকেশনে দিন আর গৃহিণীর নাম জানানো হয়। দিনগুলো শেষ হলে নিজে থেকেই আবার আগের গৃহিণীর খাবার আসে। সেই দিনগুলোতে দাম বেশি হলে দাওয়াত সাধারণত বাড়তি দামটা দেয়, আপনার সর্বোচ্চ দামের বেশি দিতে হয় না।'],
        ['cook', 'কয়েক দিনের বাড়তি বা কম গ্রাহক', 'কোনো গৃহিণী কয়েক দিন রান্না করতে না পারলে দাওয়াত তাঁর নিয়মিত গ্রাহককে সেই দিনগুলোতে আরেকজন গৃহিণীর কাছে দিতে পারে। যিনি দেবেন, তিনি নোটিফিকেশনে জানবেন কোন দিনগুলোতে প্লেট বাড়ছে; যাঁর গ্রাহক, তিনি জানবেন কোন দিনগুলোতে প্লেট কম লাগবে — দিনগুলো শেষে গ্রাহক নিজে থেকেই তাঁর কাছে ফেরেন। রান্না না করতে পারলে আগেভাগে দাওয়াত টিম বা এলাকা ম্যানেজারকে জানান।'],
        ['shahidar', 'অস্থায়ী গৃহিণী', 'দাওয়াত টিম কোনো গ্রাহককে কয়েক দিনের জন্য অন্য গৃহিণীর কাছে দিলে এলাকা ম্যানেজার নোটিফিকেশন পান — সেই দিনগুলোতে বক্স (অফিসের গ্রাহক হলে রাউন্ডও) নতুন গৃহিণীর বাসা থেকে তুলতে হয়। দিনগুলো শেষে আগের গৃহিণীর কাছে নিজে থেকে ফেরে।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F230', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
