<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner (20 Dec): an area manager can work in every area.
return new class extends Migration
{
    private const ROWS = [
        ['shahidar', 'সব এলাকার এলাকা ম্যানেজার', 'দাওয়াত কোনো এলাকা ম্যানেজারকে "সব এলাকা" দিতে পারে — তিনি যেকোনো এলাকার বক্স, অফিস রাউন্ড আর জুটিতে কাজ করতে পারেন। কোনো এলাকার নিজের ম্যানেজার থাকলে নতুন গ্রাহক আর বক্স আগে তাঁর কাছে যায়; সব এলাকার ম্যানেজার থাকেন ব্যাকআপ হিসেবে। নিজের এলাকা জানতে বা বদলাতে দাওয়াত টিমকে জিজ্ঞেস করুন।'],
    ];

    public function up(): void
    {
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic], [
                'body' => $body, 'feature' => 'F227', 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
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
