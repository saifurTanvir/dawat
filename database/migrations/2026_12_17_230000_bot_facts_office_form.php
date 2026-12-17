<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F204 (owner, 17 Dec): office lunch sign-up on our own site — the bot can send the link. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'customer', 'topic' => 'অফিসে দুপুরের খাবারের ফর্ম'],
            ['feature' => 'F204', 'is_active' => true, 'updated_at' => now(), 'body' => 'অফিসে বা কাজের জায়গায় নিয়মিত দুপুরের (বা রাতের) খাবার চাইলে dawat.cloud/office পাতায় নাম, মোবাইল নম্বর, এলাকা, কতজন খাবেন আর কবে থেকে — এটুকু দিলেই হয়; আমাদের গ্রাহক সেবা থেকে কল করে মেনু আর সময় ঠিক করে দেওয়া হয়। একজন হলেও খাবার দেওয়া হয়। টাকা দিনে, সপ্তাহে বা মাসে — যেভাবে সুবিধা।'],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', 'অফিসে দুপুরের খাবারের ফর্ম')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
