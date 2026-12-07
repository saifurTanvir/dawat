<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F162 (owner, 7 Dec night): the cook says by 9pm the day before whether she cooks
 * tomorrow and what, at what price; customers see it and say "খাব না" by 10pm; the
 * post (and the boxes) go up at 7am; the feed gets her plates when she taps "খাবার তৈরি".
 */
return new class extends Migration
{
    public function up(): void
    {
        // Tomorrow's dish, written the evening before and posted in the morning.
        Schema::create('cook_menus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('meal_slot', 20);
            $table->string('title', 200);
            $table->unsignedInteger('price_paisa');
            $table->unsignedSmallInteger('extra_plates')->default(0);
            $table->json('images')->nullable();
            $table->boolean('auto')->default(false);
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('post_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('customers_told_at')->nullable();
            $table->timestamps();
            $table->unique(['kitchen_id', 'date', 'meal_slot']);
        });

        // Plates kept off the feed until the cook taps "খাবার তৈরি".
        Schema::table('posts', function (Blueprint $table) {
            $table->boolean('hold_until_ready')->default(false)->after('plates_left');
            $table->unsignedSmallInteger('held_plates')->default(0)->after('hold_until_ready');
        });

        // The owner's times (7 Dec): both answers by 9pm, a reminder at 8:30, customers by 10pm, posts at 7am.
        $times = AppSetting::get('cutoffs');
        AppSetting::put('cutoffs', [...$times,
            'cook_tomorrow_until' => '21:00',
            'menu_reminder' => '20:30',
            'menu_until' => '21:00',
            'customer_tomorrow_until' => '22:00',
            'menu_publish' => '07:00',
        ]);

        $this->facts();
        cache()->forget('bot-facts:prompt');
    }

    private function facts(): void
    {
        $now = now();
        $set = fn (string $audience, string $topic, string $body) => DB::table('bot_facts')->updateOrInsert(
            ['audience' => $audience, 'topic' => $topic],
            ['body' => $body, 'feature' => 'F162', 'is_active' => true, 'updated_at' => $now, 'created_at' => $now],
        );

        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'আজ কী রান্না করবেন')->update(['topic' => 'কাল কী রান্না করবেন']);
        $set('cook', 'কাল কী রান্না করবেন', 'আগের দিনেই জানাতে হয় কাল কী রান্না করবেন। গৃহিণীর অ্যাপের "আজকের কাজ" পাতায় "কাল খাবার দেবেন?"-এর নিচে, যে বেলায় (দুপুর বা রাত) কাল নিয়মিত গ্রাহক আছেন সেই বেলার জন্য "কাল দুপুরে কী রান্না করবেন?" ঘরে খাবারের নাম আর এক প্লেটের দাম লিখে "পাঠান" — আগের দিন {{menu_until}} পর্যন্ত, তার আগে বদলানোও যায়। দাম গৃহিণী নিজেই ঠিক করেন, আগের দামটা বসানো থাকে, দাম লিখলে দেখায় দাওয়াতের ভাগ বাদে উনি কত পাবেন। ১-২টা ছবি আর আশেপাশের ক্রেতাদের জন্য বাড়তি প্লেটও দিতে পারেন। যে বেলায় কাল নিয়মিত গ্রাহক নেই, সেই বেলার ঘর থাকে না। {{menu_reminder}}-এ মনে করিয়ে দেওয়া হয়; {{menu_until}}-এর মধ্যে না পাঠালে আগের দামে "আজকের ঘরের খাবার" ঠিক হয়ে যায়। গ্রাহক রাতেই দেখে নেন কাল কী খাবার, কত দাম। সকাল {{menu_publish}}-এ পোস্ট হয় আর বক্স বুক হয়।');
        $set('cook', 'কাল খাবার দেবেন কিনা', 'গৃহিণীর অ্যাপের প্রথম পাতা "আজকের কাজ"-এ "কাল খাবার দেবেন?" — হ্যাঁ বা না। আগের দিন {{cook_tomorrow_from}} থেকে {{cook_tomorrow_until}} পর্যন্ত বদলানো যায়, কালকের মেনু আর দামও একই সময়ের মধ্যে দিতে হয়। কিছু না চাপলে আগের দিনের উত্তরই থাকে। "না" দিলে রাত ১২টার পর ওনার নিয়মিত গ্রাহক আর এলাকা ম্যানেজারকে জানানো হয়, এলাকা ম্যানেজার অন্য ব্যবস্থা করেন।');
        $set('cook', 'আশেপাশের ক্রেতারা কখন খাবার দেখেন', 'নিয়মিত গ্রাহকের বাইরে বাড়তি প্লেট (বা যে বেলায় নিয়মিত গ্রাহক নেই সেই বেলার পোস্ট) আশেপাশের ক্রেতারা "আজকের দাওয়াত"-এ দেখেন তখনই, যখন গৃহিণী "খাবার তৈরি" চাপেন। নিয়মিত গ্রাহক না থাকলেও খাবার তৈরি হলে অ্যাপে "খাবার তৈরি" চাপতে হয়, নইলে কেউ নিতে পারবেন না।');
        $set('customer', 'কালকের খাবার আর দাম', 'আগের দিন রাত {{menu_until}}-এ গ্রাহকের অ্যাপে (আর নোটিফিকেশনে) দেখায় কাল কোন বেলায় কী খাবার আর কত দাম। খেতে না চাইলে আগের দিন {{customer_tomorrow_until}}-এর মধ্যে অ্যাপে "খাব না" দিতে হয় — কিছু না বললে ধরা হয় খাবেন, আর সকালে বক্স বুক হয়। দাম নিজের ঠিক করা সর্বোচ্চ দামের বেশি হলে রাতেই আলাদা করে জানানো হয়; সকালে আর জিজ্ঞেস করা হয় না।');
    }

    public function down(): void
    {
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn(['hold_until_ready', 'held_plates']));
        Schema::dropIfExists('cook_menus');
    }
};
