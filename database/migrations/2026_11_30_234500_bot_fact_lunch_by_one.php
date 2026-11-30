<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F122 (owner, 30 Nov 22:44): lunch is not delivered "between 12:30 and 1" — it reaches the office
 * by 1 pm at the latest, maybe as early as 12. The bot says it the same way as the ad.
 */
return new class extends Migration
{
    private const TOPIC = 'দুপুরের খাবার কখন পৌঁছায়';

    private const OLD = 'দুপুরের খাবার সাড়ে ১২টা থেকে পৌঁছানো শুরু হয়, আর ইনশাআল্লাহ ১টার আগেই সবার বাসা বা অফিসে পৌঁছে যায়।';

    private const NEW = 'দুপুরের খাবার ইনশাআল্লাহ দুপুর ১টার মধ্যেই অফিস বা বাসায় পৌঁছে যায় — ১২টার দিকেও পৌঁছাতে পারে, তবে সবচেয়ে দেরি হলেও ১টা। "সাড়ে ১২টা থেকে ১টা" এমন সময়ের ঘর বলবেন না; বলবেন "১টার মধ্যেই"।';

    public function up(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->update(['body' => self::NEW, 'updated_at' => now()]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('topic', self::TOPIC)->update(['body' => self::OLD, 'updated_at' => now()]);
        cache()->forget('bot-facts:prompt');
    }
};
