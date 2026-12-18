<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** F213 (owner, 18 Dec): offers can run for some days, for a customer or a cook. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bot_facts')->where('audience', 'customer')->where('topic', 'অফার আর ছাড়')->update([
            'body' => 'দাওয়াত মাঝে মাঝে অফার দেয় — যেমন খাবারে অর্ধেক দাম বা ডেলিভারি ফ্রি, কোনো এক বেলার জন্য বা কয়েক দিনের সব বেলার জন্য। অফার শুধু দাওয়াতের টিম দেয়; অফার থাকলে ওই বক্সের দাম অ্যাপে কম দেখাবে, আপনি সেটুকুই দেবেন। নিজে থেকে অফার চাওয়ার কোনো ফর্ম নেই — জানতে চাইলে টিমের সাথে কথা বলুন।',
            'feature' => 'F213', 'updated_at' => now(),
        ]);
        DB::table('bot_facts')->where('audience', 'cook')->where('topic', 'অফারের বক্সে আপনার টাকা')->update([
            'body' => 'গ্রাহক অফারে কম দামে খাবার পেলেও আপনি আপনার পুরো দামই পাবেন — ছাড়টা দাওয়াত দেয়। দাওয়াত কখনো কয়েক দিনের জন্য আপনার কাছ থেকে ফি (যেমন ৳১৫) নাও নিতে পারে; তখন ওই দিনগুলোর সব বক্সে আপনি বেশি পাবেন, অ্যাপের "পাওয়া টাকা" পাতায় দেখা যাবে।',
            'feature' => 'F213', 'updated_at' => now(),
        ]);
        cache()->forget('bot-facts:prompt');
    }

    public function down(): void {}
};
