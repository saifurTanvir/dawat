<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F190 (owner, 14 Dec): Dawat's phone and WhatsApp is now 01348266767; the old number is gone everywhere. */
return new class extends Migration
{
    private const OLD = ['01685284290', '০১৬৮৫২৮৪২৯০'];

    private const NEW = ['01348266767', '০১৩৪৮২৬৬৭৬৭'];

    public function up(): void
    {
        foreach (self::OLD as $i => $old) {
            DB::table('bot_facts')->where('body', 'like', "%{$old}%")->update(['body' => DB::raw('REPLACE(body, '.DB::getPdo()->quote($old).', '.DB::getPdo()->quote(self::NEW[$i]).')'), 'updated_at' => now()]);
        }
        DB::table('bot_facts')->updateOrInsert(
            ['audience' => 'all', 'topic' => 'দাওয়াতের ফোন নম্বর'],
            ['feature' => 'F190', 'is_active' => true, 'sort_order' => (int) DB::table('bot_facts')->max('sort_order') + 10, 'body' => 'দাওয়াতের ফোন আর হোয়াটসঅ্যাপ নম্বর 01348266767 (০১৩৪৮২৬৬৭৬৭)। কল বা হোয়াটসঅ্যাপে মেসেজ — দুটোই এই নম্বরে।', 'created_at' => now(), 'updated_at' => now()],
        );
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'all')->where('topic', 'দাওয়াতের ফোন নম্বর')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
