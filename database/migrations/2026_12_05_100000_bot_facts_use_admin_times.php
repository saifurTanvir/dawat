<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The cut-off times are set by the admin now (admin → সময়সীমা). The bot's facts say
 * them through words like {{menu_until}}, which BotFact::promptText() fills with the
 * time in force — so the bot never quotes an old time after the admin changes one.
 */
return new class extends Migration
{
    /** [topic, fixed text, with the admin's time] */
    private const SWAPS = [
        ['বাকি প্লেট ফিডে', '১০ মিনিটের মধ্যে "দিতে পারছি না"', '{{decline_minutes}} মিনিটের মধ্যে "দিতে পারছি না"'],
        ['কাল খাবার দেবেন কিনা', 'আগের দিন বিকেল ৩টা থেকে রাত ১২টা পর্যন্ত বদলানো যায়', 'আগের দিন {{cook_tomorrow_from}} থেকে {{cook_tomorrow_until}} পর্যন্ত বদলানো যায়'],
        ['আজ কী রান্না করবেন', 'সকাল ১০টা পর্যন্ত, তার আগে বদলানোও যায়', '{{menu_until}} পর্যন্ত, তার আগে বদলানোও যায়'],
        ['আজ কী রান্না করবেন', '১০টার মধ্যে না পাঠালেও', '{{menu_until}}-এর মধ্যে না পাঠালেও'],
        ['আজ কী রান্না করবেন', 'সকাল ৯টায় মনে করিয়ে দেওয়া হয়', '{{menu_reminder}}-এ মনে করিয়ে দেওয়া হয়'],
        ['খাবার তৈরি বোতাম', 'দুপুরের জন্য সকাল ১০টা থেকে দুপুর ২টা, রাতের জন্য বিকেল ৫টা থেকে রাত ৯টার মধ্যে চাপা যায়', 'দুপুরের জন্য {{ready_lunch_from}} থেকে {{ready_lunch_to}}, রাতের জন্য {{ready_dinner_from}} থেকে {{ready_dinner_to}}-এর মধ্যে চাপা যায়'],
        ['কাল খাবার নেবেন কিনা', 'আগের দিন রাত ১২টা পর্যন্ত', 'আগের দিন {{customer_tomorrow_until}} পর্যন্ত'],
        ['কাল খাবার নেবেন কিনা', 'আগের রাত ১২টার মধ্যে জানাতে হয়', 'আগের দিন {{customer_tomorrow_until}}-এর মধ্যে জানাতে হয়'],
        ['গ্রাহকের সেটিংস', 'সামনের ১৪ দিনের', 'সামনের {{customer_days_ahead}} দিনের'],
        ['গ্রাহকের সেটিংস', 'আগের রাত ১২টার মধ্যে', 'আগের দিন {{customer_tomorrow_until}}-এর মধ্যে'],
        ['এলাকা ম্যানেজারের মানুষ', '(সকাল ১০টা পর্যন্ত)', '({{menu_until}} পর্যন্ত)'],
    ];

    public function up(): void
    {
        $this->swap(false);
    }

    public function down(): void
    {
        $this->swap(true);
    }

    private function swap(bool $back): void
    {
        foreach (self::SWAPS as [$topic, $fixed, $live]) {
            [$from, $to] = $back ? [$live, $fixed] : [$fixed, $live];
            foreach (DB::table('bot_facts')->where('topic', $topic)->get(['id', 'body']) as $row) {
                if (str_contains($row->body, $from)) {
                    DB::table('bot_facts')->where('id', $row->id)->update(['body' => str_replace($from, $to, $row->body), 'updated_at' => now()]);
                }
            }
        }
        Cache::forget('bot-facts:prompt');
    }
};
