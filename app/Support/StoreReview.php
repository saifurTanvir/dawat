<?php

namespace App\Support;

use App\Enums\KitchenStatus;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Geo\GeoPoint;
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
        // Owner (1 Jan): the reviewer's own demo area manager is the one exception (only the demo area, nobody real in it).
        $user = User::where('phone', $phone)->first();

        return $user !== null && ($user->isTeam() || ($user->hasRole(Roles::SHAHIDAR) && ! self::onlyDemo($user)));
    }

    public const DEMO_AREA = 'store-review-demo';

    /** An area manager whose only area is the reviewers' demo area. */
    private static function onlyDemo(User $user): bool
    {
        $slugs = $user->shahidarAreas()->pluck('slug');

        return ! $user->all_areas && $slugs->count() === 1 && $slugs->first() === self::DEMO_AREA;
    }

    /**
     * Owner (1 Jan): Google reviews the cook and delivery apps too, with the same number. So the review
     * number is also a cook (a demo kitchen) and an area manager — of a demo area that is hidden (inactive,
     * not for customers, far from Dhaka) and has nobody real in it, so no real name, address or map is shown.
     */
    public static function ensureDemo(?User $by = null): ?User
    {
        $s = self::settings();
        if (! $s['on'] || ! $s['phone']) {
            return null;
        }
        $at = GeoPoint::make(20.8600, 92.3000); // Teknaf: no real kitchen or customer within reach
        $area = Area::where('slug', self::DEMO_AREA)->first() ?? new Area;
        $area->forceFill(['name' => 'রিভিউ ডেমো (Google)', 'slug' => self::DEMO_AREA, 'is_active' => false, 'for_customers' => false, 'radius_m' => 1500, 'sort_order' => 9999]);
        $area->center = $at;
        $area->save();

        $user = User::where('phone', $s['phone'])->first() ?? new User;
        if (! $user->exists) {
            $user->forceFill(['name' => 'Google Play রিভিউ', 'phone' => $s['phone'], 'phone_verified_at' => now()])->save();
        }
        if ($user->isTeam()) {
            return null; // never turn a team member into the demo
        }
        foreach ([Roles::BUYER, Roles::COOK, Roles::SHAHIDAR] as $role) {
            if (! $user->hasRole($role)) {
                $user->assignRole($role);
            }
        }
        $user->forceFill(['all_areas' => false, 'am_pay' => 'salary'])->save();
        $user->shahidarAreas()->sync([$area->id]);

        $kitchen = $user->kitchen ?? new Kitchen;
        if (! $kitchen->exists) {
            $kitchen->forceFill(['user_id' => $user->id, 'display_name' => 'রিভিউ ডেমো রান্নাঘর', 'area_id' => $area->id,
                'pickup_address' => 'ডেমো ঠিকানা (Google Play রিভিউয়ের জন্য)', 'daily_plates' => 5, 'status' => KitchenStatus::Pending]);
            $kitchen->location = $at;
            $kitchen->save();
        }
        if ($kitchen->status !== KitchenStatus::Approved) {
            $kitchen->forceFill(['status' => KitchenStatus::Approved, 'approved_at' => now(), 'approved_by' => $by?->id])->save();
        }

        return $user;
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
        self::ensureDemo($by);

        return null;
    }
}
