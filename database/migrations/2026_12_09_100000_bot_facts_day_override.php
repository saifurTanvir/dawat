<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F176 (owner, 9 Dec): the admin or the area manager can change a cook's or a customer's
 * today/tomorrow outside the usual times, with a reason; the person is told.
 */
return new class extends Migration
{
    private const NEW = [
        ['cook', 'সময় পেরিয়ে গেলে বদলানো',
            'কালকের খাবার দেবেন কি না বা কী রান্না/দাম — এই সময় পেরিয়ে গেলে, কিংবা আজকের খাবার বা দাম বদলাতে হলে, এলাকা ম্যানেজার বা দাওয়াত টিমকে ফোন করে বলুন। ওনারা কারণ লিখে আপনার হয়ে বদলে দিতে পারেন, আপনি ফোনে জানবেন। আজকের দাম বদলালে যে বক্স এখনো রওনা হয়নি সেগুলোতেও নতুন দাম ধরা হয়। গ্রাহক বাড়লে বা কমলে ফোনে জানবেন "এক বক্স বেশি/কম"।'],
        ['customer', 'সময় পেরিয়ে গেলে বদলানো',
            'রাতের সময় পেরিয়ে গেলে, বা আজকের বক্স বুক হয়ে যাওয়ার পর আজ বা কাল খাবেন/খাবেন না বদলাতে চাইলে এলাকা ম্যানেজার বা দাওয়াত টিমকে ফোন করুন। ওনারা কারণ লিখে আপনার হয়ে বদলে দিতে পারেন — আপনার খাবারের দিন না হলেও একদিনের জন্য খাবার দেওয়া যায়। বদলালে আপনি ফোনে জানবেন। খাবার রওনা হয়ে গেলে আর বাদ দেওয়া যায় না।'],
        ['shahidar', 'আজ/কাল বদলান',
            '"আমার মানুষ" পাতায় প্রতিটি গৃহিণী আর গ্রাহকের কার্ডে "আজ/কাল বদলান" আছে — সময় পেরিয়ে গেলেও। গৃহিণীর: আজ বা কাল কোন বেলা খাবার দেবেন কি না, কী রান্না, কত দাম (আজকের দাম বদলালে রওনা হয়নি এমন বক্সেও নতুন দাম; আজ "না" দিলে বুক হওয়া বক্স বাতিল হয়ে গ্রাহক জানেন; পোস্ট না থাকলে "হ্যাঁ" দিলে তখনই পোস্ট হয়ে বক্স বুক হয়)। গ্রাহকের: আজ বা কাল কোন বেলা খাবেন কি না — ওনার দিন না হলেও; আজ খাবেন দিলে গৃহিণীর প্লেট ভরা থাকলেও প্লেট বাড়িয়ে বক্স বুক হয়। কারণ লিখতেই হয়; গৃহিণী/গ্রাহক ফোনে জানেন।'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::NEW as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(
                ['audience' => $audience, 'topic' => $topic],
                ['feature' => 'ব্যতিক্রম', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now],
            );
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        foreach (self::NEW as [$audience, $topic]) {
            DB::table('bot_facts')->where('audience', $audience)->where('topic', $topic)->delete();
        }
        cache()->forget('bot-facts:prompt');
    }
};
