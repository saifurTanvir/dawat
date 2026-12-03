<?php

use App\Models\BotFact;
use App\Models\PriceGuide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F145 (owner, 3 Dec 22:34): a list that helps cooks set a price — which meal
 * might sell for how much. The team changes it from the panel ("সম্ভাব্য দামের তালিকা").
 */
return new class extends Migration
{
    private const ITEMS = [
        [95, 'ভাত, চিকেন দোপেঁয়াজা (ব্রয়লার), সবজি'],
        [95, 'ভাত, মাছ দোপেঁয়াজা, সবজি'],
        [95, 'আচারি খিচুড়ি, স্পাইসি চিকেন আলু কারি, ভর্তা'],
        [95, 'ভাত, চিকেন আলু কারি (ব্রয়লার), সবজি'],
        [95, 'ভাত, দেশি স্টাইল চিকেন আলু কারি (ব্রয়লার), সবজি'],
        [95, 'ভাত, মাছ আলু কারি, সবজি'],
        [110, 'ভাত, চিকেন দোপেঁয়াজা, পাকোড়া, সবজি'],
        [110, 'ভাত, মাছ দোপেঁয়াজা, পাকোড়া, সবজি'],
        [110, 'আচারি খিচুড়ি, স্পাইসি চিকেন আলু কারি, ডিম ভুনা'],
        [110, 'ভাত, চিকেন আলু কারি, ভর্তা বা ভাজি, সবজি'],
        [110, 'ভাত, দেশি স্টাইল চিকেন আলু কারি, শাক বা ভাজি, সবজি'],
        [110, 'ভাত, মাছ আলু কারি, শাক বা ভাজি, সবজি'],
        [150, 'ভাত, চিকেন দোপেঁয়াজা (সোনালি), সবজি'],
        [150, 'আচারি খিচুড়ি, স্পাইসি চিকেন আলু কারি (সোনালি), ভর্তা'],
        [150, 'ভাত, চিকেন আলু কারি (সোনালি), সবজি'],
        [150, 'ভাত, দেশি স্টাইল চিকেন আলু কারি (সোনালি), সবজি'],
        [160, 'মঙ্গোলিয়ান চিকেন, ফ্রাইড রাইস'],
        [160, 'স্পাইসি গ্রিল চিকেন, আচারি খিচুড়ি, ঝাল ভর্তা'],
        [160, 'কোরিয়ান তেরিয়াকি চিকেন, ফ্রাইড রাইস'],
        [160, 'চিকেন স্টেক, ২টা পরোটা, সবজি'],
    ];

    public function up(): void
    {
        Schema::create('price_guides', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->unsignedInteger('price_paisa');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        foreach (self::ITEMS as $i => [$taka, $title]) {
            PriceGuide::create(['title' => $title, 'price_paisa' => $taka * 100, 'sort_order' => $i + 1]);
        }
        PriceGuide::syncBotFact();
    }

    public function down(): void
    {
        Schema::dropIfExists('price_guides');
        BotFact::where('audience', 'cook')->where('topic', PriceGuide::BOT_TOPIC)->delete();
    }
};
