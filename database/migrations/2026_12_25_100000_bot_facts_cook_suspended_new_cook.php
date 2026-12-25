<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (25 Dec, F243): when a cook is put on hold, Dawat moves each of her regular customers to another cook
// (or onto the list waiting for one) in the same step.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'গৃহিণী সাময়িক বন্ধ হলে', 'কোনো কারণে দাওয়াত আপনার গৃহিণীকে সাময়িকভাবে বন্ধ রাখলে আজ আর সামনের দিনের বুক হওয়া বক্সগুলো নিজে থেকেই বাতিল হয়ে যায়, সেগুলোর টাকা লাগে না। একই সময়ে দাওয়াত আপনার জন্য কাছের আরেকজন গৃহিণী ঠিক করে দেয় — অ্যাপে "আপনার নতুন গৃহিণী" নোটিফিকেশন আসে, আর নতুন গৃহিণী আজ রান্না করলে আজকের খাবারও তাঁর কাছ থেকে আসে। কাছে কারো জায়গা না থাকলে আপনি নতুন গৃহিণীর অপেক্ষায় থাকেন; দাওয়াত টিম ঠিক করে জানায়।'],
        ['shahidar', 'গৃহিণী সাময়িক বন্ধ হলে', 'কোনো গৃহিণী সাময়িক বন্ধ হলে তাঁর বুক হওয়া বক্সগুলো বাতিল হয়ে যায় আর আপনি নোটিফিকেশন পান — সেই বক্সগুলো আর তুলতে হবে না। তাঁর নিয়মিত গ্রাহকেরা অন্য গৃহিণীর কাছে যান; আপনার এলাকার হলে সাধারণত আপনিই তাঁদের এলাকা ম্যানেজার থাকেন, নতুন বক্স আপনার দিনের তালিকায় আসে।'],
    ];

    public function up(): void
    {
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->update(['body' => $body, 'feature' => 'F243', 'updated_at' => now()]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        cache()->forget('bot-facts:prompt');
    }
};
