<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F119 (owner, 30 Nov): food posts only where Dawat has area managers — Badda for now.
 * Elsewhere cooks cannot post and buyers see no posts, so nobody sells around Dawat and
 * nobody posts fake food from an area we cannot check. Admins tick "পোস্ট চালু" in
 * "এলাকা" to open an area again.
 */
return new class extends Migration
{
    public const START = ['uttar-badda', 'madhya-badda', 'dakkhin-badda', 'merul-badda', 'shahjadpur'];

    private const FACTS = [
        ['cook', 'পোস্ট দেওয়া যাচ্ছে না (বাড্ডার বাইরে)', 'এখন শুধু বাড্ডার (উত্তর, মধ্য, দক্ষিণ, মেরুল বাড্ডা আর শাহজাদপুর) রান্নাঘর খাবার পোস্ট দিতে পারেন, কারণ খাবার নেওয়া আর পৌঁছানোর এলাকা ম্যানেজার এখন শুধু সেখানেই আছেন। বাড্ডার বাইরের কেউ "পোস্ট দিতে পারছি না" বললে নরম করে এটাই বলবেন: আপনার এলাকায় দাওয়াত চালু হলে পোস্ট দেওয়া যাবে, আপনার নাম তালিকায় আছে, চালু হলে টিম জানাবে। এখন দাওয়াত অফিস আর মেসে থাকা নিয়মিত গ্রাহক খুঁজছে। কোনো তারিখ বা কবে চালু হবে বলবেন না।'],
        ['cook', 'বাড্ডায় পোস্ট দিতে', 'বাড্ডার অনুমোদিত রান্নাঘর, যাঁদের বাসার পিন দেওয়া আছে, তাঁরা অ্যাপে "আজকের রান্না পোস্ট করুন" থেকে পোস্ট দিতে পারেন। আগের মতোই, নিজে থেকে পিন বা লোকেশন চাইবেন না।'],
        ['customer', 'কোন এলাকার খাবার দেখা যায়', 'অ্যাপে এখন শুধু বাড্ডার গৃহিণীদের রান্না দেখা যায় (উত্তর, মধ্য, দক্ষিণ, মেরুল বাড্ডা আর শাহজাদপুর), কারণ ডেলিভারি এখন সেখানেই চলে। অন্য এলাকার কেউ খাবার খুঁজলে বলবেন, আপনার এলাকায় চালু হলে জানানো হবে।'],
    ];

    public function up(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->boolean('posts_open')->default(false)->after('for_customers');
        });
        DB::table('areas')->whereIn('slug', self::START)->update(['posts_open' => true]);

        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach (self::FACTS as [$audience, $topic, $body]) {
            DB::table('bot_facts')->insert([
                'audience' => $audience, 'feature' => 'F119', 'topic' => $topic, 'body' => $body,
                'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('feature', 'F119')->delete();
        cache()->forget('bot-facts:prompt');
        Schema::table('areas', fn (Blueprint $t) => $t->dropColumn('posts_open'));
    }
};
