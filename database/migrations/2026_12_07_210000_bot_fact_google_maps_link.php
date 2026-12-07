<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F157 (owner, 7 Dec): a home location can be given as a link shared from Google Maps. */
return new class extends Migration
{
    private const TOPIC = 'গুগল ম্যাপ থেকে লোকেশন দেওয়া';

    private const BODY = 'অ্যাপে বাসার লোকেশন দেওয়ার জায়গায় "🗺️ গুগল ম্যাপ খুলুন" চাপলে গুগল ম্যাপ খোলে। সেখানে নিজের বাসার ওপর আঙুল চেপে ধরলে লাল পিন পড়ে; তারপর "শেয়ার" → "লিংক কপি"। অ্যাপে ফিরে "📋 লিংক পেস্ট করুন" চাপলেই ম্যাপে পিন বসে যায় — পরে ম্যাপ সরিয়ে একদম ঠিক জায়গায় আনা যায়। চাইলে লিংকটা খোঁজার ঘরে বসিয়ে "খুঁজুন" চাপলেও হয়। হোয়াটসঅ্যাপে পাঠানো লোকেশনের লিংকও চলে।';

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (['customer', 'cook'] as $audience) {
            DB::table('bot_facts')->insert([
                'audience' => $audience, 'feature' => 'F157', 'topic' => self::TOPIC, 'body' => self::BODY,
                'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
