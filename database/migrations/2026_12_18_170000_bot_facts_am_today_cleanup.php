<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// F212 (owner, 18 Dec): the delivery man's "আজকের কাজ" has no sticker printing and no list of
// cooks whose dish for tomorrow hasn't come — that is done from "আমার মানুষ".
return new class extends Migration
{
    private const OLD = '"আজকের কাজ"-এ ওপরে এক চাপে এখনকার সব বক্সের স্টিকার প্রিন্ট হয় (প্রিন্টের পর ছোট "আবার প্রিন্ট করুন" লিংক); যে গৃহিণী খাবার পাঠাননি তাঁর নাম লাল করে, পাশে কল আর "এঁর হয়ে পাঠান"।';

    private const NEW = 'যে গৃহিণী আগামীকালের খাবার-দাম পাঠাননি, "আমার মানুষ" পাতায় তাঁর কার্ডে লাল করে লেখা থাকে ("আগামীকাল দুপুর: খাবার-দাম পাঠাননি"), সেখান থেকে কল বা "এঁর হয়ে আগামীকালের খাবার পাঠান"।';

    public function up(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'এলাকা ম্যানেজারের আজকের কাজ')
            ->update(['body' => DB::raw('REPLACE(body, '.DB::getPdo()->quote(self::OLD).', '.DB::getPdo()->quote(self::NEW).')'), 'updated_at' => now()]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'এলাকা ম্যানেজারের আজকের কাজ')
            ->update(['body' => DB::raw('REPLACE(body, '.DB::getPdo()->quote(self::NEW).', '.DB::getPdo()->quote(self::OLD).')')]);
        cache()->forget('bot-facts:prompt');
    }
};
