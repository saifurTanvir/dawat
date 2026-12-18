<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** F206 (owner, 18 Dec): who took a place's map on the first visit, and when. */
return new class extends Migration
{
    private const TABLES = ['kitchens', 'customers', 'companies'];

    public function up(): void
    {
        foreach (self::TABLES as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->foreignId('location_set_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('location_set_at')->nullable();
            });
        }

        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'shahidar', 'topic' => 'প্রথমবার গেলে ম্যাপ নেওয়া'],
            ['feature' => 'F206', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => now(), 'updated_at' => now(),
                'body' => 'যে গৃহিণীর বাসা, গ্রাহকের বাসা বা অফিসের ম্যাপ এখনো নেই, সেখানে প্রথমবার গেলে অ্যাপ লোকেশন চাইবে: পিকআপ বা বুঝিয়ে দেওয়ার সময় ঠিক জায়গায় (গেটের সামনে) দাঁড়িয়ে লোকেশন নিতে হবে — না নিলে পিকআপ বা ডেলিভারি হবে না। ফোনের লোকেশন চালু রাখুন; ±১০০ মিটারের বেশি ভুল হলে খোলা জায়গায় দাঁড়িয়ে আবার নিন। একবার নেওয়া হলে আর চাইবে না।'],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropConstrainedForeignId('location_set_by');
                $table->dropColumn('location_set_at');
            });
        }
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'প্রথমবার গেলে ম্যাপ নেওয়া')->delete();
    }
};
