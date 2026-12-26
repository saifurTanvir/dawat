<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (26 Dec, F244): the Android app installs from dawat.cloud/app until the Play Store has it; iPhones add the site from Safari.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'দাওয়াত অ্যাপ কীভাবে নেবেন', 'অ্যান্ড্রয়েড ফোনে: dawat.cloud/app খুলে "Android অ্যাপ নামান" চাপুন, নামানো শেষে ফাইলটা খুলে "ইনস্টল" দিন — ফোন "অজানা অ্যাপ" বললে "অনুমতি দিন"। Play Store-এ অ্যাপ আসার আগ পর্যন্ত এভাবেই নিতে হবে; অ্যাপ নিজে থেকেই নতুন হয়। আইফোনে এই ফাইল চলে না: Safari-তে dawat.cloud/app খুলে নিচের শেয়ার (⬆️) চাপুন → "Add to Home Screen" — একই দাওয়াত হোম স্ক্রিনে চলে আসে।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F244', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
