<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F123 (owner, 30 Nov 22:56): the bot only promises lunch by 1 pm — no "maybe at 12" or any
 * earlier time, so the team keeps a free hand on when it arrives.
 */
return new class extends Migration
{
    private const TOPIC = 'দুপুরের খাবার কখন পৌঁছায়';

    private const OLD = 'দুপুরের খাবার ইনশাআল্লাহ দুপুর ১টার মধ্যেই অফিস বা বাসায় পৌঁছে যায় — ১২টার দিকেও পৌঁছাতে পারে, তবে সবচেয়ে দেরি হলেও ১টা। "সাড়ে ১২টা থেকে ১টা" এমন সময়ের ঘর বলবেন না; বলবেন "১টার মধ্যেই"।';

    private const NEW = 'দুপুরের খাবার ইনশাআল্লাহ দুপুর ১টার মধ্যেই অফিস বা বাসায় পৌঁছে যায়। শুধু এটুকুই বলবেন — এর আগে কোনো সময় (১২টা, সাড়ে ১২টা ইত্যাদি) বা সময়ের ঘর বলবেন না।';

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
