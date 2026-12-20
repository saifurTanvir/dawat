<?php

namespace App\Services\Regular;

use App\Actions\EnsurePerson;
use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Models\FormLead;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\Admin\Removal;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner (21 Dec): "খাবার নেবেন না" — a customer or a lead who said no goes to one list (the
 * customers' "খাবার নেবেন না" tab, status Stopped) with why, and a far follow-up date so the
 * team reaches them again some months later. The follow-up is an ordinary remark, so it shows
 * in "আজকের ফলো-আপ" when its day comes.
 */
final class Declines
{
    public const REASONS = [
        'price' => 'দাম বেশি',
        'taste' => 'খাবার পছন্দ হয়নি',
        'cook_self' => 'নিজেরাই রান্না করেন',
        'outside' => 'এলাকার বাইরে',
        'moved' => 'অন্য শহরে চলে গেছেন',
        'other' => 'অন্য কারণ',
    ];

    /** When to reach again: key => months (null: a date given; 'never': no follow-up). */
    public const WHEN = ['1' => '১ মাস পর', '3' => '৩ মাস পর', '6' => '৬ মাস পর', 'date' => 'নিজে তারিখ দিন', 'never' => 'আর যোগাযোগ নয়'];

    public static function defaultWhen(?string $reason): string
    {
        return $reason === 'outside' ? '6' : '3';
    }

    /** The follow-up day from the form's choice, counted from $from (today by default). */
    public static function followUpOn(string $when, ?string $date = null, ?string $from = null): ?string
    {
        return match (true) {
            $when === 'never' => null,
            $when === 'date' => $date ? Carbon::parse($date)->toDateString() : null,
            default => Carbon::parse($from ?? BookingPlanner::today())->addMonthsNoOverflow((int) $when)->toDateString(),
        };
    }

    public static function label(?string $reason): string
    {
        return self::REASONS[$reason] ?? 'অন্য কারণ';
    }

    /** A customer says no: the pair (if any) ends, the status becomes "খাবার নেবেন না". */
    public function decline(Customer $customer, string $reason, ?string $note, ?string $followUpOn, User $by): Customer
    {
        if (! array_key_exists($reason, self::REASONS)) {
            throw ValidationException::withMessages(['reason' => 'কারণ বাছুন।']);
        }
        $why = self::label($reason).(filled($note) ? ' — '.trim($note) : '');

        DB::transaction(function () use ($customer, $reason, $note, $followUpOn, $by, $why) {
            // Boxes still to come are cancelled (those on their way or delivered stay, with their money).
            app(Removal::class)->cancelUpcoming(Order::where('customer_id', $customer->id), 'খাবার নেবেন না');
            $pairing = $customer->pairing()->with('kitchen')->first();
            $pairing?->forceFill(['ended_at' => now(), 'end_reason' => 'খাবার নেবেন না: '.$why, 'ended_by' => $by->id])->save();
            if ($pairing) {
                $plates = Order::banglaDigits((string) max(1, (int) $customer->plates));
                Push::toUser($pairing->kitchen?->user_id, 'একজন নিয়মিত গ্রাহক কম', "একজন নিয়মিত গ্রাহক আর খাবার নেবেন না — এখন থেকে {$plates} প্লেট কম লাগবে।", '/cook', 'decline-'.$customer->id);
                Push::toUser($pairing->shahidar_id, 'গ্রাহক আর খাবার নেবেন না', ($customer->user?->name ?: 'একজন গ্রাহক').' — জুটি খুলে দেওয়া হয়েছে, সামনের বক্স বাতিল।', '/shahidar', 'decline-am-'.$customer->id);
            }
            $customer->forceFill([
                'status' => CustomerStatus::Stopped, 'decline_reason' => $reason,
                'decline_note' => filled($note) ? mb_substr(trim($note), 0, 300) : null, 'declined_at' => now(),
            ])->save();
            $this->remark($customer->user_id, $why, $followUpOn, $by);
        });

        return $customer->fresh();
    }

    /**
     * A lead says no (or lives outside): they leave the leads' list and join the same list.
     * Someone already eating with us is not touched — only the lead is closed.
     */
    public function fromLead(FormLead $lead, string $reason, ?string $note, ?string $followUpOn, User $by, ?int $areaId = null): ?Customer
    {
        $status = $reason === 'outside' ? 'outside' : 'not_interested';
        $lead->forceFill(['status' => $status, 'note' => filled($note) ? trim($note) : $lead->note, 'follow_up_on' => null,
            'handled_by' => $by->id, 'called_at' => $lead->called_at ?? now()])->save();
        $areaId ??= $lead->guessAreaId();
        if (blank($lead->phone) || $lead->is_test) {
            return null;
        }
        if (! $areaId) {
            throw ValidationException::withMessages(['area_id' => 'কোন এলাকার মানুষ, বাছুন।']);
        }

        return DB::transaction(function () use ($lead, $reason, $note, $followUpOn, $by, $areaId) {
            $user = app(EnsurePerson::class)($lead->phone, $lead->name, Roles::BUYER);
            $lead->forceFill(['user_id' => $user->id])->save();
            $customer = $user->customer;
            if ($customer && $customer->status !== CustomerStatus::Stopped) {
                return $customer; // they are with us already
            }
            $customer ??= new Customer(['user_id' => $user->id, 'source' => 'ad_lead', 'meal_slots' => [], 'weekdays' => [], 'plates' => 1]);
            $customer->forceFill([
                'area_id' => $customer->area_id ?? $areaId,
                'address' => $customer->address ?: (mb_substr(trim((string) $lead->area), 0, 250) ?: 'লিড থেকে — ঠিকানা নেওয়া হয়নি'),
                'note' => $customer->note ?? $lead->customerNote(),
                'status' => CustomerStatus::Stopped, 'decline_reason' => $reason,
                'decline_note' => filled($note) ? mb_substr(trim($note), 0, 300) : null, 'declined_at' => now(),
            ])->save();
            $this->remark($user->id, self::label($reason).(filled($note) ? ' — '.trim($note) : '').' (লিড থেকে)', $followUpOn, $by);

            return $customer;
        });
    }

    /** Back on the list: waiting for a pair again. */
    public function restart(Customer $customer): void
    {
        $customer->forceFill(['status' => CustomerStatus::Waiting, 'declined_at' => null])->save();
    }

    private function remark(int $userId, string $why, ?string $followUpOn, User $by): void
    {
        Remark::where('user_id', $userId)->open()->get()->each(fn (Remark $r) => $r->close($by, 'খাবার নেবেন না'));
        Remark::create([
            'user_id' => $userId, 'created_by' => $by->id, 'follow_up_on' => $followUpOn,
            'body' => 'খাবার নেবেন না: '.$why.($followUpOn ? ' — আবার যোগাযোগ '.Order::banglaDigits(Carbon::parse($followUpOn)->format('j/n/Y')) : ''),
        ]);
    }
}
