<?php

namespace App\Jobs;

use App\Models\OfficeDrop;
use App\Models\User;
use App\Services\Otp\OtpDeliveryFailedException;
use App\Services\Otp\OtpPurpose;
use App\Services\Otp\OtpSender;
use App\Services\Push\Push;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** F68: tells the office's contact person the drop is coming, and its handover code. */
class SendOfficeDropCode implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $dropId, public string $code) {}

    public function handle(OtpSender $sender): void
    {
        $drop = OfficeDrop::with(['company.contact', 'receiver.user'])->find($this->dropId);
        $company = $drop?->company;
        // F182: the trip's receiver — one of the team, or the office's own person — else the office contact.
        $user = $company?->receivesByTeam() && $drop->receiver?->user ? $drop->receiver->user
            : ($company?->receiver_phone ? User::where('phone', $company->receiver_phone)->first() : $company?->contact);
        $phone = $company?->receivesByTeam() && $drop->receiver?->user ? $drop->receiver->user->phone
            : ($company?->receiver_phone ?: $company?->contact?->phone);
        if (! $phone) {
            return;
        }
        $slot = $drop->meal_slot->label();

        if ($this->attempts() === 1 && $user) {
            Push::toUser($user, "আজ {$slot}: অফিসের খাবার আসছে", "এলাকা ম্যানেজার এলে সব বক্স বুঝে নিয়ে কোড বলবেন: {$this->code}", '/', 'drop-'.$drop->id);
        }
        if (! config('dawat.orders.sms')) {
            return;
        }

        try {
            $sender->send($phone, $this->code, OtpPurpose::OfficeDrop, ['slot' => $slot, 'company' => $company->name]);
        } catch (OtpDeliveryFailedException) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);
        }
    }
}
