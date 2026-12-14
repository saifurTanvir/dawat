<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F192 (owner, 14 Dec): the bot reads Dawat's phone and email from "যোগাযোগের তথ্য", not from fixed text. */
return new class extends Migration
{
    private const FACTS = [
        ['all', 'দাওয়াতের ফোন নম্বর', 'দাওয়াতের ফোন নম্বর {{contact_phone}}, হোয়াটসঅ্যাপ {{contact_whatsapp}}। কল বা হোয়াটসঅ্যাপে মেসেজ — যেকোনোটায় যোগাযোগ করা যায়।'],
        ['all', 'দাওয়াতের ইমেইল', 'দাওয়াতের অফিসিয়াল ইমেইল {{contact_email}}। প্রশ্ন, অভিযোগ, ব্যবসার প্রস্তাব বা তথ্য মুছে দেওয়ার অনুরোধ এই ঠিকানায় পাঠানো যায়। তাড়াতাড়ি উত্তর লাগলে ফোন বা হোয়াটসঅ্যাপই ভালো।'],
    ];

    public function up(): void
    {
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'F192', 'is_active' => true, 'body' => $body, 'updated_at' => now()],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        cache()->forget('bot-facts:prompt');
    }
};
