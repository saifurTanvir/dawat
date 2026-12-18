<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F214 (owner, 18 Dec): UI copy from "Dawat_Bangla_UI_Copy_Master" — the bot uses the same words as the app:
// the sign-in button is now "লগইন করুন", and নাস্তা is spelt নাশতা.
return new class extends Migration
{
    private const SWAPS = [
        '"ঢুকুন" চেপে সেই নম্বর দিয়ে ঢুকতে হয়' => '"লগইন করুন" চেপে সেই নম্বর দিয়ে লগইন করতে হয়',
        '"ঢুকুন"' => '"লগইন করুন"',
        'নাস্তা' => 'নাশতা',
    ];

    public function up(): void
    {
        $this->swap(self::SWAPS);
    }

    public function down(): void
    {
        $this->swap(array_flip(array_slice(self::SWAPS, 0, 2, true)));
    }

    private function swap(array $pairs): void
    {
        foreach (DB::table('bot_facts')->get(['id', 'body']) as $f) {
            $body = strtr($f->body, $pairs);
            if ($body !== $f->body) {
                DB::table('bot_facts')->where('id', $f->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
        cache()->forget('bot-facts:prompt');
    }
};
