<?php

namespace App\Services\Routing;

use App\Models\AppSetting;
use App\Models\User;

/**
 * F134/F162: road times from the router are for empty roads; this factor brings them to
 * Dhaka's real ones. Set from the admin ("রাউন্ডের পথের হিসাব"); until then, ROUND_TIME_FACTOR.
 */
final class TimeFactor
{
    public const KEY = 'round_time_factor';

    public const MIN = 0.5;

    public const MAX = 3.0;

    public static function get(): float
    {
        $saved = AppSetting::get(self::KEY)['value'] ?? null;

        return is_numeric($saved) ? (float) $saved : (float) config('dawat.rounds.time_factor', 1.0);
    }

    /** True when the admin has set it (not the server default). */
    public static function isSet(): bool
    {
        return is_numeric(AppSetting::get(self::KEY)['value'] ?? null);
    }

    public static function set(float $value, ?User $by = null): float
    {
        $value = round(min(self::MAX, max(self::MIN, $value)), 2);
        AppSetting::put(self::KEY, ['value' => $value], $by);

        return $value;
    }

    public static function reset(?User $by = null): void
    {
        AppSetting::put(self::KEY, [], $by);
    }
}
