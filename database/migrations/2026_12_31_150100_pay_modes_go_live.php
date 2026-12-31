<?php

use App\Models\AppSetting;
use App\Services\Money\PayModes;
use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F262 (owner, 31 Dec — "from today"): every customer on a flat ৳200, every cook who doesn't name her price
 * on ৳120 (the column defaults), area managers per person. Today's and later boxes not yet paid, billed or
 * settled follow; the bot learns the new rules.
 */
return new class extends Migration
{
    private const CUSTOMER = '৩১ ডিসেম্বর ২০২৬ থেকে দাওয়াতের নিয়মিত গ্রাহকের এক প্লেটের দাম সব মিলিয়ে একটাই — সাধারণত ৳২০০; ডেলিভারি আর বক্সের খরচ এর মধ্যেই, কোন গৃহিণী রাঁধলেন বা কতদূর থেকে এল তাতে দাম বদলায় না। কারো জন্য দাওয়াত টিম আলাদা দাম বা আগের মতো হিসাব করা দাম (খাবার + ডেলিভারি + বক্স) রাখতে পারে; অ্যাপে প্রতিটা খাবারের পাশে আসল দাম লেখা থাকে। অফার বা ৫ নম্বর খাবারের ছাড় থাকলে এর থেকে কমে।';

    private const COOK = '৩০ ডিসেম্বর ২০২৬ থেকে গৃহিণীকে আর দাম বলতে হয় না — আগের যেকোনো কথার বদলে এটাই নিয়ম। কাল কী রাঁধবেন, শুধু খাবারের নাম (আর ইচ্ছা হলে ছবি) পাঠালেই হবে। ৩১ ডিসেম্বর থেকে গৃহিণী প্রতি প্লেট একটা ঠিক করা টাকা পান (সাধারণত ৳১২০) — দাওয়াতের অংশ বা বক্সের টাকা কিছু কাটা হয় না, গ্রাহক কত দিলেন তার সাথে সম্পর্ক নেই; অ্যাপে "আপনি পাবেন" লেখা থাকে। কোনো গৃহিণীকে নিজে দাম বলতে হলে দাওয়াত টিম তাঁর জন্য সেটা চালু করে দেয় — তখন অ্যাপে দামের ঘর আসে আর সেই দাম থেকে আগের মতো দাওয়াতের অংশ ও বক্সের টাকা কেটে বাকিটা পান।';

    public function up(): void
    {
        // F259's setting was for everyone: if it was already per parcel, the area managers stay per parcel.
        $s = AppSetting::get('shahidar_pay');
        if (in_array($s['type'] ?? null, ['percent', 'fixed'], true)) {
            DB::table('users')->whereIn('id', DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', Roles::SHAHIDAR)->where('model_type', 'App\\Models\\User')->select('model_id'))
                ->update(['am_pay' => 'parcel']);
        }

        PayModes::refreshAll();

        $now = now();
        DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'খাবারের দাম (৩০ ডিসেম্বর থেকে)')
            ->update(['topic' => 'খাবারের দাম (৩১ ডিসেম্বর থেকে)', 'body' => self::CUSTOMER, 'feature' => 'F262', 'updated_at' => $now]);
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'খাবারের দাম কে ঠিক করে (৩০ ডিসেম্বর থেকে)')
            ->update(['body' => self::COOK, 'feature' => 'F262', 'updated_at' => $now]);
        DB::table('bot_facts')->where('audience', 'shahidar')->where('topic', 'এলাকা ম্যানেজারের টাকা')->update([
            'body' => DB::raw("REPLACE(body, 'অ্যাডমিন প্রতি পার্সেলে আয় চালু করলে', 'দাওয়াত টিম কাউকে প্রতি পার্সেলে আয়ে রাখলে')"),
            'updated_at' => $now,
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void {}
};
