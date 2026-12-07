<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F154 (owner, 7 Dec): every text box in the app and website has a mic for speaking instead of typing. */
return new class extends Migration
{
    private const ROWS = [
        'customer' => 'অ্যাপ বা ওয়েবসাইটের যেকোনো লেখার ঘরে চাপ দিলে ঘরের শেষ মাথায় একটা মাইকের বোতাম আসে। সেটা চেপে বাংলায় বললেই লেখা হয়ে যায় — নাম, ঠিকানা, খাবার নিয়ে কিছু, সব জায়গায়। ফোন নম্বরের ঘরে বললে সংখ্যা হয়ে বসে। প্রথমবার ফোন মাইকের অনুমতি চাইবে, "Allow" দিতে হবে। ফোনের Chrome-এ সবচেয়ে ভালো চলে; যে ব্রাউজারে চলে না সেখানে বোতামটা দেখা যায় না, তখন কিবোর্ডের মাইক চাপলেও হয়।',
        'cook' => 'অ্যাপের যেকোনো লেখার ঘরে (খাবারের নাম, বিবরণ ইত্যাদি) চাপ দিলে ঘরের শেষ মাথায় একটা মাইকের বোতাম আসে। সেটা চেপে বাংলায় বললেই লেখা হয়ে যায়, টাইপ করতে হয় না। প্রথমবার ফোন মাইকের অনুমতি চাইবে, "Allow" দিতে হবে।',
    ];

    private const TOPIC = 'বলে লেখা (মাইক)';

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::ROWS as $audience => $body) {
            DB::table('bot_facts')->insert([
                'audience' => $audience, 'feature' => 'F154', 'topic' => self::TOPIC, 'body' => $body,
                'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->delete();
        cache()->forget('bot-facts:prompt');
    }
};
