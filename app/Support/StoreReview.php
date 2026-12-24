<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * F237 (owner, 24 Dec): Google Play and the App Store test the apps themselves and cannot get our
 * SMS, so one number the admin chooses signs in with a fixed code the admin sets — no SMS is sent.
 * Off unless switched on; never works for a team member's or an area manager's number.
 */
class StoreReview
{
    public const KEY = 'store_review';

    public static function settings(): array
    {
        return AppSetting::get(self::KEY) + ['on' => false, 'phone' => null, 'code_hash' => null];
    }

    /** The review number, when the review login is on. */
    public static function isReviewPhone(string $phone): bool
    {
        $s = self::settings();

        return $s['on'] && $s['phone'] && $s['code_hash'] && $s['phone'] === $phone && ! self::isTeam($phone);
    }

    public static function accepts(string $phone, string $code): bool
    {
        return self::isReviewPhone($phone) && Hash::check($code, self::settings()['code_hash']);
    }

    public static function isTeam(string $phone): bool
    {
        // Admins, staff and area managers see real people's details — never a reviewer's login.
        $user = User::where('phone', $phone)->first();

        return $user !== null && ($user->isTeam() || $user->hasRole(Roles::SHAHIDAR));
    }

    public static function save(bool $on, ?string $phone, ?string $code, ?User $by): ?string
    {
        $phone = $phone ? PhoneNumber::normalize($phone) : null;
        if ($on && ! $phone) {
            return 'ঠিক মোবাইল নম্বর দিন (01XXXXXXXXX)।';
        }
        if ($phone && self::isTeam($phone)) {
            return 'এটা টিমের কারও বা এলাকা ম্যানেজারের নম্বর — রিভিউয়ের জন্য আলাদা একটা নম্বর দিন।';
        }
        $old = self::settings();
        $hash = filled($code) ? Hash::make($code) : ($old['phone'] === $phone ? $old['code_hash'] : null);
        if ($on && ! $hash) {
            return '৬ অঙ্কের কোড দিন।';
        }
        AppSetting::put(self::KEY, ['on' => $on, 'phone' => $phone, 'code_hash' => $hash], $by);

        return null;
    }
}
