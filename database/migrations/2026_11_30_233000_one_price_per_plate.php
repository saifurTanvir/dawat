<?php

use App\Services\Money\CookFees;
use App\Services\Money\PriceCalculator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * F121 (owner, 30 Nov 22:13), on top of F120: the final pricing, one price for customers.
 * - Cook: ৳15 a plate to Dawat, nothing else comes off (no delivery share).
 * - Customer: one price per plate — the cook's price + ৳25 delivery inside; no
 *   breakdown anywhere. Delivery is now per plate (was per box).
 * - Area manager: ৳25 a parcel (config default; DAWAT_SHAHIDAR_PER_PARCEL overrides).
 * Customers' "most per plate" limits were in the cook's price; they move up by the
 * delivery so the same boxes are booked as before. Bot facts say the same.
 */
return new class extends Migration
{
    private const FEE = 2500;

    /**
     * [audience, topic, old text, new text] — replaced inside the body when found. The old texts are
     * what F120 (2026_11_30_230000) wrote, which still told customers the delivery charge apart.
     */
    private const FACTS = [
        ['customer', 'খাবারের দাম (গ্রাহকের জন্য)',
            'খাবারের দাম গৃহিণী ঠিক করেন, তার সাথে প্রতি প্লেটে ২৫ টাকা ডেলিভারি চার্জ — সব মিলিয়ে ১৩০ টাকা থেকে, সাধারণত ১৩০ থেকে ১৮৫ টাকা (যেমন ভাত, মাছ ভাজি, ফুলকপির তরকারি: খাবার ১২০ + ডেলিভারি ২৫ = ১৪৫ টাকা)। দাম জিজ্ঞেস করলে ডেলিভারিসহ পুরো দামটাই বলবেন: "১৩০ টাকা থেকে"।',
            'দাম প্লেটপ্রতি ১৩০ টাকা থেকে, সাধারণত ১৩০ থেকে ১৮৫ টাকা (যেমন ভাত, মাছ ভাজি, ফুলকপির তরকারি ১৪৫ টাকা)। এই দামের মধ্যেই বাসা বা অফিসে পৌঁছে দেওয়া — আলাদা কোনো ডেলিভারি চার্জ নেই, যে দাম বলা হয় সেটাই দিতে হয়। দামের ভাগ (গৃহিণী কত পান, ডেলিভারি বা দাওয়াত কত রাখে) গ্রাহককে বলবেন না। দাম জিজ্ঞেস করলে বলবেন: "১৩০ টাকা থেকে"।'],
        ['customer', 'অফিসে প্রথম লাঞ্চ (ট্রায়াল)',
            'ভালো লাগলে স্বাভাবিক দাম দেবেন (ডেলিভারিসহ ১৩০ টাকা থেকে)',
            'ভালো লাগলে স্বাভাবিক দাম দেবেন (১৩০ টাকা থেকে, আলাদা কোনো চার্জ নেই)'],
        ['cook', 'উনি কত পান',
            'ডেলিভারির খরচ গৃহিণীর দাম থেকে কাটা হয় না, গ্রাহক আলাদা দেন।',
            'ডেলিভারির কোনো খরচ গৃহিণীর দাম থেকে কাটা হয় না।'],
        ['shahidar', 'এলাকা ম্যানেজার (ডেলিভারি) হতে চাইলে',
            'আয়: প্রতিটা পার্সেলে ১৫ টাকা। যেমন দিনে ২০ পার্সেলে ৩০০ টাকা, ৫০ পার্সেলে ৭৫০ টাকা, ১০০ পার্সেলে ১,৫০০ টাকা — মাসে ২৬ দিনে প্রায় ৩৯,০০০ টাকা।',
            'আয়: প্রতিটা পার্সেলে ২৫ টাকা। যেমন দিনে ২০ পার্সেলে ৫০০ টাকা, ৫০ পার্সেলে ১,২৫০ টাকা, ১০০ পার্সেলে ২,৫০০ টাকা।'],
    ];

    public function up(): void
    {
        $now = now();

        $fees = DB::table('app_settings')->where('key', CookFees::KEY)->value('value');
        $fees = $fees ? json_decode($fees, true) : [];
        $fees = ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0] + $fees;
        $fees['platform_fee_type'] = 'fixed';
        $fees['platform_fee_value'] = 1500;
        $fees['delivery_cut_type'] = 'fixed';
        $fees['delivery_cut_value'] = 0;
        DB::table('app_settings')->updateOrInsert(['key' => CookFees::KEY], ['value' => json_encode($fees), 'updated_at' => $now]);

        // Limits move up by the delivery first, then every area gets the fee.
        DB::table('customers')->whereNotNull('max_price_paisa')->update(['max_price_paisa' => DB::raw('max_price_paisa + '.self::FEE)]);
        DB::table('areas')->update(['delivery_fee_paisa' => self::FEE, 'updated_at' => $now]);

        DB::table('app_settings')->updateOrInsert(['key' => PriceCalculator::KEY], ['value' => json_encode(PriceCalculator::defaults()), 'updated_at' => $now]);

        foreach (self::FACTS as [$audience, $topic, $old, $new]) {
            $row = DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->first();
            if ($row && str_contains($row->body, $old)) {
                DB::table('bot_facts')->where('id', $row->id)->update(['body' => str_replace($old, $new, $row->body), 'updated_at' => $now]);
            }
        }

        foreach ([CookFees::KEY, PriceCalculator::KEY] as $key) {
            Cache::forget('app-setting:'.$key);
        }
        Cache::forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::FACTS as [$audience, $topic, $old, $new]) {
            $row = DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->first();
            if ($row) {
                DB::table('bot_facts')->where('id', $row->id)->update(['body' => str_replace($new, $old, $row->body)]);
            }
        }
        DB::table('customers')->whereNotNull('max_price_paisa')->update(['max_price_paisa' => DB::raw('GREATEST(0, max_price_paisa - '.self::FEE.')')]);
        // Fees and area charges are not put back; set them from the panel if needed.
        Cache::forget('bot-facts:prompt');
    }
};
