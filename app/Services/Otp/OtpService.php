<?php

namespace App\Services\Otp;

use App\Enums\UserStatus;
use App\Models\OtpCode;
use App\Models\User;
use App\Support\Roles;
use App\Support\StoreReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class OtpService
{
    /** Seconds before the same phone may ask for another code. */
    public const RESEND_AFTER = 60;

    public const MAX_PER_HOUR = 5;

    public const MAX_ATTEMPTS = 5;

    /** F50: how the code that was just used had been sent. */
    private ?string $lastChannel = null;

    private ?int $lastCreatedBy = null;

    public function __construct(private readonly OtpSender $sender) {}

    /**
     * Creates and sends a new code.
     *
     * @throws OtpThrottledException
     * @throws OtpDeliveryFailedException
     */
    public function request(string $phone, ?string $ip = null, OtpPurpose $purpose = OtpPurpose::Login, array $context = []): void
    {
        if (StoreReview::isReviewPhone($phone)) {
            return; // F237: the store reviewer types the fixed code; no SMS
        }
        $latest = OtpCode::where('phone', $phone)->latest('id')->first();
        // Staging test numbers (owner, 3 and 11 Dec: 013 admin, 014 delivery, 015 Customer Experience, 016 Operation Head, 017 cooks, 018 customers — 01X000000NN) may ask as often as they like.
        $tester = app()->environment('staging') && preg_match('/^01[3-8]000000\d\d$/', $phone);
        if (! $tester && $latest && $latest->created_at->diffInSeconds(now()) < self::RESEND_AFTER) {
            throw new OtpThrottledException(self::RESEND_AFTER - (int) $latest->created_at->diffInSeconds(now()));
        }

        $sentLastHour = OtpCode::where('phone', $phone)->where('created_at', '>', now()->subHour())->count();
        if (! $tester && $sentLastHour >= self::MAX_PER_HOUR) {
            throw new OtpThrottledException(3600);
        }

        $code = $this->generateCode();
        // F50: asking again soon after: send it worded differently, in case a filter held the first one back.
        $retry = $latest && $latest->created_at->gt(now()->subMinutes(15));

        $otp = DB::transaction(function () use ($phone, $code, $ip) {
            // Only the newest code works.
            OtpCode::where('phone', $phone)->whereNull('consumed_at')->update(['consumed_at' => now()]);

            return OtpCode::create([
                'phone' => $phone,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes((int) config('services.otp.ttl_minutes', 5)),
                'ip' => $ip,
            ]);
        });

        try {
            $this->sender->send($phone, $code, $purpose, $context + ($retry ? ['retry' => true] : []));
        } catch (OtpDeliveryFailedException $e) {
            // Not delivered: let the person ask again straight away.
            $otp->delete();
            throw $e;
        }
    }

    /**
     * Checks the code. On success returns the user, creating one on first sign-in.
     * Returns null when the code is wrong, expired or has had too many attempts.
     */
    public function verify(string $phone, string $code): ?User
    {
        return DB::transaction(function () use ($phone, $code) {
            if (! $this->consume($phone, $code)) {
                return null;
            }

            $user = User::firstOrCreate(['phone' => $phone], ['status' => UserStatus::Active]);
            if ($user->wasRecentlyCreated) {
                // Everyone starts as a buyer; becoming a cook is a separate, reviewed step.
                $user->assignRole(Roles::BUYER);
            }
            // F50: an SMS code confirms the number; a code the admin sent on WhatsApp does not.
            LoginHelp::markVerified($user, $this->lastChannel === 'whatsapp' ? 'whatsapp' : 'sms', $this->lastCreatedBy);

            return $user;
        });
    }

    /**
     * True when $code is the newest unexpired code for $phone; uses it up.
     * Wrong guesses count towards MAX_ATTEMPTS. Does not sign anyone in.
     */
    public function consume(string $phone, string $code): bool
    {
        if (StoreReview::accepts($phone, $code)) {
            return true;
        }
        if (self::anyCodeAccepted()) {
            // Local shortcut: use up whatever code was sent and accept any code of the right length.
            OtpCode::where('phone', $phone)->usable()->update(['consumed_at' => now()]);

            return strlen($code) === (int) config('services.otp.length', 6) && ctype_digit($code);
        }

        return DB::transaction(function () use ($phone, $code) {
            $otp = OtpCode::where('phone', $phone)->usable()->latest('id')->lockForUpdate()->first();

            if (! $otp || $otp->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            $otp->increment('attempts');

            if (! Hash::check($code, $otp->code_hash)) {
                return false;
            }

            $otp->forceFill(['consumed_at' => now()])->save();
            $this->lastChannel = $otp->channel ?? 'sms';
            $this->lastCreatedBy = $otp->created_by;

            return true;
        });
    }

    /**
     * OTP_ANY_CODE works only on a developer's machine (APP_ENV=local), never
     * in production, staging or tests, whatever the .env says.
     */
    public static function anyCodeAccepted(): bool
    {
        return config('services.otp.any_code') === true && app()->environment('local', 'staging');
    }

    private function generateCode(): string
    {
        $length = (int) config('services.otp.length', 6);

        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }
}
