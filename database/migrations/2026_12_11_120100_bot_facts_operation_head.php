<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F184 (owner, 11 Dec): the Operation Head sets each trip's delivery man and earns a small share. */
return new class extends Migration
{
    private const TOPIC = 'কে ট্রিপ দেন (অপারেশন হেড)';

    public function up(): void
    {
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'shahidar', 'topic' => self::TOPIC],
            ['feature' => 'F184', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => now(), 'updated_at' => now(),
                'body' => 'দাওয়াতের অপারেশন হেড ঠিক করেন কোন ট্রিপ (অফিসের ট্রিপ বা বাসার বক্স) কোন ডেলিভারি ম্যান নেবেন। ট্রিপ বদল বা কোনো সমস্যা হলে ওনাকে বা দাওয়াত টিমকে জানান। ওনার ঠিক করা ট্রিপে সফল ডেলিভারি হলে ডেলিভারি চার্জের একটা ছোট ভাগ (দাওয়াতের নিয়ম অনুযায়ী, এখন ৫%) ওনার আয় হয়; নিয়ম অনুযায়ী এটা রাইডারের ভাড়া থেকে কাটা যেতে পারে — ঠিক হিসাব "আমার আয়" পাতায় দেখবেন, নিশ্চিত না হলে মানুষ লাগবে চিহ্ন দিন।'],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
