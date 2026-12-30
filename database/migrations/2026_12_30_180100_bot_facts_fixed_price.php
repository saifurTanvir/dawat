<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (30 Dec): cooks send only the dish; the plate price is Dawat's (৳200) unless a cook is set to name her own.
return new class extends Migration
{
    private const ROWS = [
        ['cook', 'খাবারের দাম কে ঠিক করে (৩০ ডিসেম্বর থেকে)', '৩০ ডিসেম্বর ২০২৬ থেকে গৃহিণীকে আর দাম বলতে হয় না — আগের যেকোনো কথার বদলে এটাই নিয়ম। কাল কী রাঁধবেন, শুধু খাবারের নাম (আর ইচ্ছা হলে ছবি) পাঠালেই হবে। প্রতি প্লেটের দাম দাওয়াত ঠিক করে দেয় (এখন ৳২০০); আপনার পাওনা এই দাম থেকে আগের নিয়মে হিসাব হয়, অ্যাপে "আপনি পাবেন" লেখা থাকে। কোনো গৃহিণীকে নিজে দাম বলতে হলে দাওয়াত টিম তাঁর জন্য সেটা চালু করে দেয়, তখন অ্যাপে আবার দামের ঘর আসে।'],
        ['customer', 'খাবারের দাম (৩০ ডিসেম্বর থেকে)', '৩০ ডিসেম্বর ২০২৬ থেকে বেশিরভাগ গৃহিণীর খাবারের এক প্লেটের দাম দাওয়াত ঠিক করে দেয় — এখন ৳২০০। এর সাথে আগের মতো ডেলিভারি চার্জ আর বক্সের ভাগ যোগ হয়, অফার বা ৫ নম্বর খাবারের ছাড় থাকলে কমে। অ্যাপে প্রতিটা খাবারের পাশে মোট দাম লেখা থাকে।'],
        ['shahidar', 'গৃহিণীর হয়ে রান্নার কথা পাঠালে দাম', '৩০ ডিসেম্বর ২০২৬ থেকে বেশিরভাগ গৃহিণীর দাম দাওয়াত ঠিক করে (এখন ৳২০০) — গৃহিণীর হয়ে রান্নার কথা পাঠালে শুধু খাবারের নাম দিলেই হবে, দামের ঘর আসে না।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F257', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
