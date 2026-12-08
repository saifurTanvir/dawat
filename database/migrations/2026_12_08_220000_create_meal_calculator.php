<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Meal price calculator (owner, 8 Dec 21:19): a cook builds a plate — rice, then
 * "+" a curry, a side, a bhorta, dal — picks her oil, and sees what it costs her
 * to cook, a fair price, what she gets and what the customer pays. Every market
 * price and every dish is set from the panel. Starting numbers are Dhaka's market
 * in the first week of December 2026 (project doc "খাবারের-দামের-গাইড-বাজারদর").
 */
return new class extends Migration
{
    /** [key, name, unit, taka per unit, kind]. Chicken is the live-bird price the market quotes. */
    private const INGREDIENTS = [
        ['nazir', 'নাজির চাল', 'kg', 85, 'rice'],
        ['miniket', 'মিনিকেট চাল', 'kg', 85, 'rice'],
        ['paijam', 'পাইজাম চাল', 'kg', 62.5, 'rice'],
        ['br28', 'আটাশ চাল', 'kg', 59, 'rice'],
        ['coarse', 'মোটা চাল (স্বর্ণা)', 'kg', 52.5, 'rice'],
        ['chinigura', 'চিনিগুড়া চাল', 'kg', 150, 'rice'],
        ['soy_loose', 'সয়াবিন তেল (খোলা)', 'litre', 188, 'oil'],
        ['soy_bottle', 'সয়াবিন তেল (বোতল)', 'litre', 207, 'oil'],
        ['mustard', 'সরিষার তেল', 'litre', 220, 'oil'],
        ['broiler', 'ব্রয়লার মুরগি (জীবিত)', 'kg', 170, 'other'],
        ['sonali', 'সোনালি মুরগি (জীবিত)', 'kg', 315, 'other'],
        ['cock', 'পাকিস্তানি/কক মুরগি (জীবিত)', 'kg', 330, 'other'],
        ['deshi', 'দেশি মুরগি (জীবিত)', 'kg', 630, 'other'],
        ['beef', 'গরুর মাংস', 'kg', 800, 'other'],
        ['mutton', 'খাসির মাংস', 'kg', 1200, 'other'],
        ['rui', 'রুই মাছ (মাঝারি)', 'kg', 400, 'other'],
        ['katla', 'কাতলা মাছ', 'kg', 400, 'other'],
        ['pangas', 'পাঙাশ মাছ', 'kg', 210, 'other'],
        ['tilapia', 'তেলাপিয়া মাছ', 'kg', 250, 'other'],
        ['koi', 'চাষের কই', 'kg', 215, 'other'],
        ['pabda', 'পাবদা মাছ', 'kg', 350, 'other'],
        ['shing', 'চাষের শিং', 'kg', 300, 'other'],
        ['tengra', 'টেংরা মাছ', 'kg', 500, 'other'],
        ['prawn', 'চিংড়ি', 'kg', 1000, 'other'],
        ['egg', 'ডিম', 'dozen', 130, 'other'],
        ['dal_coarse', 'মসুর ডাল (মোটা)', 'kg', 95, 'other'],
        ['dal_deshi', 'মসুর ডাল (দেশি)', 'kg', 155, 'other'],
        ['veg', 'সবজি (গড়)', 'kg', 90, 'other'],
        ['potato', 'আলু', 'kg', 100, 'other'],
        ['brinjal', 'বেগুন', 'kg', 90, 'other'],
        ['tomato', 'টমেটো', 'kg', 150, 'other'],
        ['cauliflower', 'ফুলকপি', 'kg', 60, 'other'],
        ['greens', 'শাক', 'kg', 60, 'other'],
        ['shutki', 'শুঁটকি', 'kg', 800, 'other'],
    ];

    /** [section, group, name, ingredient key, quantity, yield %, oil ml, other taka (masala, onion…)] */
    private const DISHES = [
        ['rice', null, 'ভাত (পাইজাম চাল)', 'paijam', 150, 100, 0, 0],
        ['rice', null, 'ভাত (আটাশ চাল)', 'br28', 150, 100, 0, 0],
        ['rice', null, 'ভাত (নাজির চাল)', 'nazir', 150, 100, 0, 0],
        ['rice', null, 'ভাত (মিনিকেট চাল)', 'miniket', 150, 100, 0, 0],
        ['rice', null, 'ভাত (মোটা চাল)', 'coarse', 150, 100, 0, 0],
        ['rice', null, 'পোলাও (চিনিগুড়া চাল)', 'chinigura', 120, 100, 15, 5],
        ['main', 'মুরগি', 'ব্রয়লার তরকারি / ঝাল (২ পিস)', 'broiler', 180, 70, 20, 9],
        ['main', 'মুরগি', 'ব্রয়লার আলু দিয়ে (২ পিস)', 'broiler', 180, 70, 20, 12],
        ['main', 'মুরগি', 'সোনালি মুরগি (২ পিস)', 'sonali', 150, 68, 20, 9],
        ['main', 'মুরগি', 'পাকিস্তানি/কক মুরগি (২ পিস)', 'cock', 150, 68, 20, 9],
        ['main', 'মুরগি', 'দেশি মুরগি (২ পিস)', 'deshi', 150, 65, 20, 9],
        ['main', 'মাছ', 'রুই ঝোল / ভুনা (১ পিস)', 'rui', 100, 85, 20, 9],
        ['main', 'মাছ', 'রুই সবজি দিয়ে (১ পিস)', 'rui', 100, 85, 20, 14],
        ['main', 'মাছ', 'কাতলা ভুনা (১ পিস)', 'katla', 100, 85, 20, 9],
        ['main', 'মাছ', 'পাঙাশ (১ পিস)', 'pangas', 120, 100, 20, 9],
        ['main', 'মাছ', 'তেলাপিয়া (১টা)', 'tilapia', 150, 100, 20, 9],
        ['main', 'মাছ', 'কই (২টা)', 'koi', 150, 100, 20, 9],
        ['main', 'মাছ', 'পাবদা (২টা)', 'pabda', 120, 100, 20, 9],
        ['main', 'মাছ', 'শিং (২–৩টা)', 'shing', 120, 100, 20, 9],
        ['main', 'মাছ', 'টেংরা', 'tengra', 100, 100, 20, 9],
        ['main', 'মাছ', 'চিংড়ি ভুনা', 'prawn', 70, 100, 20, 9],
        ['main', 'মাংস', 'গরু ভুনা', 'beef', 120, 100, 25, 12],
        ['main', 'মাংস', 'খাসি ভুনা', 'mutton', 120, 100, 25, 12],
        ['main', 'ডিম', 'ডিম ভুনা / কারি (১টা)', 'egg', 1, 100, 10, 8],
        ['main', 'ডিম', 'ডিম ভাজি / অমলেট (১টা)', 'egg', 1, 100, 10, 3],
        ['side', null, 'মিক্সড সবজি', 'veg', 120, 100, 10, 3],
        ['side', null, 'আলু ভাজি', 'potato', 100, 100, 10, 2],
        ['side', null, 'বেগুন ভাজি', 'brinjal', 100, 100, 15, 2],
        ['side', null, 'ফুলকপি ভাজি', 'cauliflower', 120, 100, 10, 2],
        ['side', null, 'শাক ভাজি', 'greens', 100, 100, 8, 2],
        ['bhorta', null, 'আলু ভর্তা', 'potato', 80, 100, 5, 2],
        ['bhorta', null, 'ডাল ভর্তা', 'dal_coarse', 25, 100, 5, 3],
        ['bhorta', null, 'বেগুন ভর্তা', 'brinjal', 100, 100, 5, 2],
        ['bhorta', null, 'টমেটো ভর্তা', 'tomato', 80, 100, 5, 2],
        ['bhorta', null, 'ডিম ভর্তা', 'egg', 1, 100, 5, 2],
        ['bhorta', null, 'শুঁটকি ভর্তা', 'shutki', 20, 100, 5, 3],
        ['bhorta', null, 'চিংড়ি ভর্তা', 'prawn', 25, 100, 5, 2],
        ['dal', null, 'পাতলা ডাল', 'dal_coarse', 25, 100, 5, 2.5],
        ['dal', null, 'ঘন ডাল', 'dal_deshi', 35, 100, 7, 3],
        ['extra', null, 'সালাদ', null, 0, 100, 0, 5],
    ];

    public function up(): void
    {
        Schema::create('meal_ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('unit', 10); // kg, litre, dozen, piece
            $table->unsignedInteger('price_paisa');
            $table->string('kind', 10)->default('other'); // rice, oil, other
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('meal_dishes', function (Blueprint $table) {
            $table->id();
            $table->string('section', 10); // rice, main, side, bhorta, dal, extra
            $table->string('group', 40)->nullable(); // for main curries: মুরগি, মাছ, মাংস, ডিম…
            $table->string('name', 120);
            $table->foreignId('meal_ingredient_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 8, 2)->default(0); // grams or ml for kg/litre, pieces otherwise
            $table->unsignedTinyInteger('yield_percent')->default(100);
            $table->unsignedSmallInteger('oil_ml')->default(0);
            $table->unsignedInteger('other_paisa')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        $ids = [];
        foreach (self::INGREDIENTS as $i => [$key, $name, $unit, $taka, $kind]) {
            $ids[$key] = DB::table('meal_ingredients')->insertGetId([
                'name' => $name, 'unit' => $unit, 'price_paisa' => (int) round($taka * 100), 'kind' => $kind,
                'sort_order' => $i + 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (self::DISHES as $i => [$section, $group, $name, $key, $qty, $yield, $oil, $other]) {
            DB::table('meal_dishes')->insert([
                'section' => $section, 'group' => $group, 'name' => $name,
                'meal_ingredient_id' => $key ? $ids[$key] : null, 'quantity' => $qty, 'yield_percent' => $yield,
                'oil_ml' => $oil, 'other_paisa' => (int) round($other * 100),
                'sort_order' => $i + 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('app_settings')->updateOrInsert(['key' => 'meal_calculator'], [
            'value' => json_encode(['profit_paisa' => 3000, 'gas_paisa' => 400, 'round_to' => 1000, 'oil_id' => $ids['soy_loose']]),
            'updated_at' => $now,
        ]);
        Cache::forget('app-setting:meal_calculator');

        DB::table('bot_facts')->insert([
            'audience' => 'cook',
            'topic' => 'দাম হিসাব (ক্যালকুলেটর)',
            'feature' => 'F175',
            'body' => 'গৃহিণীর অ্যাপে "দাম হিসাব" পাতায় উনি নিজের প্লেট বানিয়ে দেখতে পারেন: প্রথমে কোন চালের ভাত, তারপর "+" চেপে মূল তরকারি (মুরগি, মাছ, মাংস বা ডিম — কোনটা), সবজি, ভর্তা, ডাল; আর কোন তেলে রাঁধবেন। অ্যাপ দেখায় বাজারদরে এক প্লেট রাঁধতে কত খরচ, কত দাম রাখলে ভালো, উনি কত পাবেন আর হাতে কত থাকবে, আর গ্রাহক কত দেখবেন। নিজের পছন্দের দাম লিখেও দেখা যায়। বাজারদর দাওয়াতের টিম নিয়মিত বদলায়। দাম কত রাখবেন জানতে চাইলে এই পাতা দেখতে বলবেন।',
            'is_active' => true,
            'sort_order' => 510,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Cache::forget('bot-facts:prompt');
    }

    public function down(): void
    {
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'দাম হিসাব (ক্যালকুলেটর)')->delete();
        DB::table('app_settings')->where('key', 'meal_calculator')->delete();
        Schema::dropIfExists('meal_dishes');
        Schema::dropIfExists('meal_ingredients');
        Cache::forget('bot-facts:prompt');
    }
};
