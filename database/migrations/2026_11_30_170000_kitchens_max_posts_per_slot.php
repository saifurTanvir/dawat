<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F125 (owner, 30 Nov): one meal from a cook per meal of the day; the admin can
 * allow a cook more. Null = the default (one). Cooks are told it by the bot.
 */
return new class extends Migration
{
    private const FACTS = [
        ['cook', 'এক বেলায় একটা খাবার', 'দাওয়াত প্রতি বেলায় (সকালের নাস্তা, দুপুর, বিকেলের নাস্তা, রাত) একজন গৃহিণীর কাছ থেকে একটাই খাবার নেয়। এক বেলার পোস্ট দেওয়া হয়ে গেলে সেই বেলায় আজ আর নতুন পোস্ট দেওয়া যায় না; অন্য বেলার পোস্ট দেওয়া যায়। প্লেট বেশি রান্না হলে একই পোস্টে প্লেট বাড়িয়ে দিন। কারো বিশেষ দরকার হলে দাওয়াত টিম বেশি দেওয়ার সুযোগ দিতে পারে।'],
    ];

    public function up(): void
    {
        Schema::table('kitchens', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_posts_per_slot')->nullable()->after('daily_plates');
        });

        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->insert([
                'audience' => $audience, 'feature' => 'F125', 'topic' => $topic, 'body' => $body,
                'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->whereIn('topic', array_column(self::FACTS, 1))->delete();
        cache()->forget('bot-facts:prompt');

        Schema::table('kitchens', function (Blueprint $table) {
            $table->dropColumn('max_posts_per_slot');
        });
    }
};
