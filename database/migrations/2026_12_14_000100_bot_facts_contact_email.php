<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F189 (owner, 14 Dec): Dawat's official email. */
return new class extends Migration
{
    private const FACTS = [
        ['all', 'দাওয়াতের ইমেইল', 'দাওয়াতের অফিসিয়াল ইমেইল hello@dawat.cloud। প্রশ্ন, অভিযোগ, ব্যবসার প্রস্তাব বা তথ্য মুছে দেওয়ার অনুরোধ এই ঠিকানায় পাঠানো যায়। তাড়াতাড়ি উত্তর লাগলে ফোন বা হোয়াটসঅ্যাপই ভালো।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F189', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => $body, 'created_at' => now(), 'updated_at' => now()],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::FACTS as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
