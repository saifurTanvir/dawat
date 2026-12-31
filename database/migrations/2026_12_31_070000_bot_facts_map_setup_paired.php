<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F259 follow-up (owner, 31 Dec): "ম্যাপ সেটআপ" lists only the customers and cooks paired with him. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'ম্যাপ সেটআপ')->update([
            'body' => DB::raw("REPLACE(body, 'নিজের আর নিজের এলাকার গ্রাহক ও গৃহিণীদের তালিকা', 'শুধু তাঁর সাথে জুটি আছে এমন গ্রাহক ও গৃহিণীদের তালিকা')"),
            'updated_at' => now(),
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void {}
};
