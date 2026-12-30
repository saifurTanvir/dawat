<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (30 Dec): loyalty — 10 points a meal, every 5th meal ৳10/20/30/40 off.
return new class extends Migration
{
    private const ROWS = [
        ['customer', 'পয়েন্ট আর প্রতি ৫ নম্বর খাবারে ছাড়', 'দাওয়াতের প্রতিটা খাবার (একটা বক্স, যত প্লেটই হোক) পৌঁছালে আপনি ১০ পয়েন্ট পান। আর প্রতি ৫ নম্বর খাবারে ছাড়: ৫ নম্বরে ৳১০, ১০ নম্বরে ৳২০, ১৫ নম্বরে ৳৩০, ২০ নম্বরে ৳৪০ — তারপর আবার ২৫ নম্বরে ৳১০ থেকে শুরু। ছাড়টা নিজে থেকেই সেই খাবারের দামে বসে যায়, কিছু করতে হয় না। নিয়মিত খাবার আর ফিডের অর্ডার দুটোই গোনা হয়; বাতিল হওয়া বক্স গোনা হয় না। গণনা শুরু ৩০ ডিসেম্বর ২০২৬ থেকে। কত পয়েন্ট হলো আর পরের ছাড় কবে, অ্যাপের "আজকের খাবার" আর "আমার খাবার" পাতায় দেখা যায়। পয়েন্ট দিয়ে কী পাওয়া যাবে তা দাওয়াত পরে জানাবে।'],
        ['cook', 'গ্রাহকের ৫ নম্বর খাবারের ছাড়', 'গ্রাহকেরা প্রতি ৫ নম্বর খাবারে ৳১০–৪০ ছাড় পান — এই ছাড় দাওয়াত দেয়, আপনার পাওনা একটুও কমে না।'],
        ['shahidar', 'গ্রাহকের ৫ নম্বর খাবারের ছাড়', 'গ্রাহকেরা প্রতি ৫ নম্বর খাবারে ৳১০–৪০ ছাড় পান, ছাড়টা বক্সের দামেই ধরা থাকে। তাই কোনো বক্সে টাকা কম দেখালে সেটাই নেবেন — অ্যাপে যা লেখা সেটাই ঠিক। আপনার আয় কমে না।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F253', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
