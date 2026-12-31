<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F261 (Play Store, 31 Dec): how anyone deletes their own account. */
return new class extends Migration
{
    private const BODY = 'যে কেউ নিজের অ্যাকাউন্ট নিজেই মুছতে পারেন: দাওয়াতের অ্যাপে উপরে "বের হন" চাপলে অ্যাকাউন্টের পাতা আসে, সেখানে "অ্যাকাউন্ট মুছতে চাই" → "হ্যাঁ, মুছে দিন"। ওয়েবে লগইন করে dawat.cloud/account-এ একই বোতাম। নাম, ফোন নম্বর, ঠিকানা আর বুকিং মুছে যায়, সব ফোন থেকে বের হয়ে যান; আইনে যে টাকার হিসাব রাখতে হয় তা কিছুদিন থাকে, ৭ দিনের মধ্যে মোছা শেষ হয়। ঢুকতে না পারলে Messenger-এ বা hello@dawat.cloud-এ "আমার তথ্য মুছে দিন" আর অ্যাকাউন্টের নম্বর লিখলে আমরা মুছে দিই। নিয়ম: https://dawat.cloud/privacy#delete';

    public function up(): void
    {
        $now = now();
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'all', 'topic' => 'অ্যাকাউন্ট মুছে ফেলা'],
            ['feature' => 'F261', 'body' => self::BODY, 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => $now, 'updated_at' => $now],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'all')->where('topic', 'অ্যাকাউন্ট মুছে ফেলা')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
