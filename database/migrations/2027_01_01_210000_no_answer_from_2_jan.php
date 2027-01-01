<?php

use App\Models\Pairing;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Services\Regular\NoAnswer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F266 follow-up (owner, 1 Jan 20:34): the rules count from tomorrow's (2 Jan) food — tonight's "নেব" counts.
 * Customers who must say yes are told now (app notification, free).
 */
return new class extends Migration
{
    public function up(): void
    {
        $r = NoAnswer::rules();
        NoAnswer::save($r['customer'], $r['cook'], '2027-01-02');
        DB::table('bot_facts')->where('feature', 'রাতে না জানালে কী হয়')->update([
            'body' => DB::raw("REPLACE(body, '৩ জানুয়ারি ২০২৭-এর খাবার থেকে', '২ জানুয়ারি ২০২৭-এর খাবার থেকে')"), 'updated_at' => now(),
        ]);
        cache()->forget('bot-facts:prompt');

        $tomorrow = BookingPlanner::today() < '2027-01-02' ? '2027-01-02' : null;
        if (! $tomorrow || ! config('dawat.no_answer') || app()->runningUnitTests()) {
            return;
        }
        Pairing::open()->with('customer')->get()->pluck('customer')->filter()->unique('id')
            ->filter(fn ($c) => NoAnswer::mustConfirm($c, $tomorrow))
            ->each(fn ($c) => Push::toUser($c->user_id, 'কাল খাবার নেবেন? "নেব" চাপুন',
                'নতুন নিয়ম: আজ রাত ১২টার মধ্যে অ্যাপে কালকের খাবারে "নেব" চাপুন। না চাপলে কাল খাবার যাবে না।',
                '/regular', 'no-answer-start-'.$c->id));
    }

    public function down(): void {}
};
