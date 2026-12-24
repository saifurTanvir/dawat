<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (25 Dec, F242): when Dawat puts a cook on hold, her booked boxes are cancelled and people are told.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'গৃহিণী সাময়িক বন্ধ হলে', 'কোনো কারণে দাওয়াত আপনার গৃহিণীকে সাময়িকভাবে বন্ধ রাখলে আজ আর সামনের দিনের বুক হওয়া বক্সগুলো নিজে থেকেই বাতিল হয়ে যায়, সেগুলোর টাকা লাগে না, আর আপনি অ্যাপে নোটিফিকেশন পান। দাওয়াত টিম যোগাযোগ করে নতুন গৃহিণীর ব্যবস্থা করে।'],
        ['cook', 'সাময়িক বন্ধ হলে', 'দাওয়াত আপনাকে সাময়িকভাবে বন্ধ রাখলে আপনার ফিডের পোস্ট নেমে যায় আর আজ থেকে সামনের যত বক্স বুক ছিল সব বাতিল হয় — সেগুলো রান্না করতে হবে না। কারণ অ্যাপে দেখা যায়; আবার চালু করতে দাওয়াত টিমের সাথে কথা বলুন।'],
        ['shahidar', 'গৃহিণী সাময়িক বন্ধ হলে', 'কোনো গৃহিণী সাময়িক বন্ধ হলে তাঁর বুক হওয়া বক্সগুলো বাতিল হয়ে যায় আর আপনি নোটিফিকেশন পান — সেই বক্সগুলো আর তুলতে হবে না।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F242', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
