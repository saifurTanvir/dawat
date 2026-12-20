<?php

use App\Actions\EnsurePerson;
use App\Models\FormLead;
use App\Support\PhoneNumber;
use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner (21 Dec): "খাবার নেবেন না" — why, and when. Old stopped customers and old refused or
 * outside leads join the list, each with a follow-up 3 months (outside: 6) after they said no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('decline_reason', 20)->nullable()->after('status');
            $table->string('decline_note', 300)->nullable()->after('decline_reason');
            $table->timestamp('declined_at')->nullable()->after('decline_note');
        });

        $today = now('Asia/Dhaka')->toDateString();
        $remark = function (int $userId, string $body, string $from, int $months) use ($today) {
            if (DB::table('remarks')->where('user_id', $userId)->whereNotNull('follow_up_on')->whereNull('done_at')->exists()) {
                return;
            }
            $on = Carbon::parse($from)->addMonthsNoOverflow($months)->toDateString();
            DB::table('remarks')->insert(['user_id' => $userId, 'body' => $body.' — আবার যোগাযোগ', 'follow_up_on' => max($on, $today),
                'created_at' => now(), 'updated_at' => now()]);
        };

        // 1. customers stopped before: why = what was written when the pair ended
        foreach (DB::table('customers')->where('status', 'stopped')->get() as $c) {
            $why = DB::table('pairings')->where('customer_id', $c->id)->whereNotNull('end_reason')->orderByDesc('ended_at')->value('end_reason');
            DB::table('customers')->where('id', $c->id)->update(['decline_reason' => 'other', 'decline_note' => $why ? mb_substr($why, 0, 300) : null, 'declined_at' => $c->updated_at]);
            $remark($c->user_id, 'খাবার নেবেন না: '.($why ?: 'আগে বন্ধ করা'), Carbon::parse($c->updated_at ?? now())->toDateString(), 3);
        }

        // 2. leads who said no, or live outside
        foreach (FormLead::whereIn('status', ['not_interested', 'outside'])->where('is_test', false)->whereNotNull('phone')->get() as $lead) {
            $phone = PhoneNumber::normalize($lead->phone);
            $area = $lead->guessAreaId();
            if (! $phone || ! $area) {
                continue; // stays in the leads' list (status filter) — no area to put them in
            }
            $user = app(EnsurePerson::class)($phone, $lead->name, Roles::BUYER);
            $lead->forceFill(['user_id' => $user->id])->save();
            if (DB::table('customers')->where('user_id', $user->id)->exists()) {
                continue; // a customer already (eating, waiting or stopped above)
            }
            $reason = $lead->status === 'outside' ? 'outside' : 'other';
            DB::table('customers')->insert([
                'user_id' => $user->id, 'area_id' => $area, 'address' => mb_substr(trim((string) $lead->area), 0, 250) ?: 'লিড থেকে — ঠিকানা নেওয়া হয়নি',
                'note' => $lead->customerNote(), 'status' => 'stopped', 'decline_reason' => $reason, 'decline_note' => $lead->note ? mb_substr($lead->note, 0, 300) : null,
                'declined_at' => $lead->called_at ?? $lead->lead_at, 'meal_slots' => '[]', 'weekdays' => '[]', 'plates' => 1, 'source' => 'ad_lead',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $remark($user->id, 'খাবার নেবেন না: '.($reason === 'outside' ? 'এলাকার বাইরে' : 'রাজি নন').' (লিড থেকে)',
                Carbon::parse($lead->called_at ?? $lead->lead_at ?? now())->toDateString(), $reason === 'outside' ? 6 : 3);
        }
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['decline_reason', 'decline_note', 'declined_at']));
    }
};
