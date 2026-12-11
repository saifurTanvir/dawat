<?php

use App\Support\AdminFeatures;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * F188 (owner, 12 Dec): a customer not eating, a cook not cooking, food not liked and
 * guest-meal requests go to Customer Experience — no longer to the area manager. They
 * call, write remarks and close each one in "গ্রাহক সেবা → সমস্যা ও অনুরোধ".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cx_issues', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20); // skip, change, pick, cook_off, low_review, guest
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('kitchen_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('meal_choice_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('box_review_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('guest_meal_id')->nullable()->constrained()->nullOnDelete();
            $t->date('service_date')->nullable();
            $t->string('meal_slot', 10)->nullable();
            $t->string('title', 160);
            $t->text('body')->nullable();
            $t->string('status', 10)->default('open')->index();
            $t->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('handled_at')->nullable();
            $t->string('note', 300)->nullable();
            $t->timestamp('alerted_at')->nullable(); // admins told it waited too long
            $t->timestamps();
            $t->index(['kind', 'service_date']);
        });

        // Customer Experience gets the new menu.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $p = Permission::findOrCreate(AdminFeatures::PREFIX.'cx', 'web');
        Role::query()->where('name', 'Customer Experience')->where('guard_name', 'web')->first()?->givePermissionTo($p);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // What people are told.
        $now = now();
        $sort = (int) DB::table('bot_facts')->max('sort_order');
        foreach ([
            ['customer', 'সমস্যা হলে কে দেখেন',
                'আজ বা কাল খাবেন না, অন্য খাবার চান, খাবার পছন্দ হয়নি, গৃহিণী রান্না করতে পারছেন না, বা অতিথির জন্য খাবার — এসব এখন দাওয়াতের গ্রাহক সেবা (Customer Experience) দেখেন; অ্যাপে জানালেই ওনারা ফোন করে ব্যবস্থা করেন। এলাকা ম্যানেজার বা ডেলিভারি ম্যান শুধু খাবার তোলেন আর পৌঁছে দেন।'],
            ['cook', 'রান্না না করলে কে দেখেন',
                'আজ বা কাল রান্না করতে না পারলে অ্যাপে জানান — আপনার গ্রাহকদের ব্যবস্থা দাওয়াতের গ্রাহক সেবা (Customer Experience) করেন, ওনারা দরকার হলে আপনাকে ফোন করবেন। গ্রাহকের রিভিউ খারাপ হলে ওনারাই আপনার সাথে কথা বলেন।'],
            ['shahidar', 'গ্রাহকের সমস্যা কার কাজ',
                'গ্রাহক খাবেন না, অন্য খাবার চান, খাবার পছন্দ হয়নি, গৃহিণী রান্না করবেন না, অতিথির খাবার — এসব এখন দাওয়াতের গ্রাহক সেবার কাজ; আপনার অ্যাপে এগুলোর নোটিফিকেশন বা অনুরোধ আর আসে না। আপনি শুধু আজকের তালিকার বক্স তুলবেন আর পৌঁছে দেবেন; কোনো বক্স বাতিল হলে তালিকা থেকে নিজেই সরে যায়।'],
        ] as [$audience, $topic, $body]) {
            DB::table('bot_facts')->updateOrInsert(['audience' => $audience, 'topic' => $topic],
                ['feature' => 'গ্রাহক সেবা', 'body' => $body, 'is_active' => true, 'sort_order' => $sort += 10, 'created_at' => $now, 'updated_at' => $now]);
        }
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void
    {
        Schema::dropIfExists('cx_issues');
        DB::table('bot_facts')->where('feature', 'গ্রাহক সেবা')->delete();
        cache()->forget('bot-facts:prompt');
    }
};
