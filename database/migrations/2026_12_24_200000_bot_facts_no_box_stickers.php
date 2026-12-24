<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F238 (owner, 24 Dec): box stickers and scanning are gone. The bot stops telling anyone about
 * QR stickers on boxes; delivery is confirmed with the customer's SMS code (or without it).
 */
return new class extends Migration
{
    private const SWAPS = [
        ['বক্স দাওয়াত দেয়, প্রতিটা বক্সে QR স্টিকার।', 'বক্স দাওয়াত দেয়।'],
        ['প্রতিটা বক্সে QR স্টিকার থাকে; গ্রাহক স্টিকার স্ক্যান করে বা কোড দিয়ে "খাবার পেয়েছি" নিশ্চিত করেন।', 'এলাকা ম্যানেজার বক্স হাতে দেন; গ্রাহক SMS-এ পাওয়া ৪ অঙ্কের কোডটা এলাকা ম্যানেজারকে বললে খাবার পৌঁছানো নিশ্চিত হয়। বক্সে কোনো স্টিকার নেই, কিছু স্ক্যান করতে হয় না।'],
        ['স্টিকার স্ক্যান করতে হয় না, শুধু লাগিয়ে দেওয়া।', 'বক্সে কোনো স্টিকার নেই, কিছু স্ক্যান করতে হয় না।'],
    ];

    public function up(): void
    {
        $this->swap(0, 1);
    }

    public function down(): void
    {
        $this->swap(1, 0);
    }

    private function swap(int $from, int $to): void
    {
        foreach (DB::table('bot_facts')->get(['id', 'body']) as $fact) {
            $body = $fact->body;
            foreach (self::SWAPS as $pair) {
                $body = str_replace($pair[$from], $pair[$to], $body);
            }
            if ($body !== $fact->body) {
                DB::table('bot_facts')->where('id', $fact->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
    }
};
