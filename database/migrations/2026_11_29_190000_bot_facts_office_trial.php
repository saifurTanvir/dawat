<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F115 (owner, 29 Nov 19:01): the Badda office-lunch ad offers each office its first lunch on trial —
 * pay the normal price if they liked it, nothing if they didn't; first 20 offices, one person each.
 */
return new class extends Migration
{
    /** The sentence F105 wrote (its ড় is ড + nukta), matched loosely so either spelling is found. */
    private const OLD_REGULAR_RE = '/কোনো অফার বা ছা\S+ কথা বলবেন না — দাম স্বাভাবিক।/u';

    private const OLD_REGULAR = "কোনো অফার বা ছা\u{09A1}\u{09BC}ের কথা বলবেন না — দাম স্বাভাবিক।";

    private const NEW_REGULAR = 'অফার শুধু একটাই: "অফিসে প্রথম লাঞ্চ" (নিচের নিয়মে)। এর বাইরে কোনো ছাড় বা অফারের কথা বলবেন না — দাম স্বাভাবিক।';

    private const FACT = [
        'customer',
        'অফিসে প্রথম লাঞ্চ (ট্রায়াল)',
        'বাড্ডার অফিসগুলোর জন্য: অফিস থেকে একজন প্রথম দিনের দুপুরের খাবার খেয়ে দেখবেন। ভালো লাগলে স্বাভাবিক দাম দেবেন, ভালো না লাগলে কোনো টাকা দিতে হবে না। শুধু প্রথম ২০টা অফিস, প্রতি অফিসে একবারই, একজনের জন্য। এলাকা: বাড্ডা লিংক রোড, উত্তর/মধ্য/দক্ষিণ/মেরুল বাড্ডা, বাঁশতলা, নতুন বাজার আর বারিধারার পাশের অংশ — এর বাইরের অফিস হলে বলবেন এখন এই এলাকায় শুরু হচ্ছে, পরে জানানো হবে। আগ্রহী হলে আগের মতোই: প্রথমে মোবাইল নম্বর, তারপর অফিসের নাম আর ঠিকানা। কোন দিন খাবার যাবে, টিম ফোন করে ঠিক করবে — নিজে থেকে কোনো দিন বা তারিখ বলবেন না।',
    ];

    public function up(): void
    {
        $now = now();
        $regular = DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'নিয়মিত গ্রাহক হতে চাইলে')->first();
        if ($regular) {
            DB::table('bot_facts')->where('id', $regular->id)->update([
                'body' => preg_replace(self::OLD_REGULAR_RE, self::NEW_REGULAR, $regular->body, 1), 'updated_at' => $now,
            ]);
        }
        [$audience, $topic, $body] = self::FACT;
        DB::table('bot_facts')->insert([
            'audience' => $audience, 'feature' => 'F115', 'topic' => $topic, 'body' => $body, 'is_active' => true,
            'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'created_at' => $now, 'updated_at' => $now,
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::FACT[1])->delete();
        $regular = DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'নিয়মিত গ্রাহক হতে চাইলে')->first();
        if ($regular) {
            DB::table('bot_facts')->where('id', $regular->id)->update(['body' => str_replace(self::NEW_REGULAR, self::OLD_REGULAR, $regular->body)]);
        }
        cache()->forget('bot-facts:prompt');
    }
};
