<?php

namespace App\Services\Calls;

use App\Models\AppSetting;

/**
 * F208 (owner, 18 Dec): the night call work — fetching recordings from Drive, turning them into text,
 * writing the text file for the CX report — is off until the business grows (the free model's Bangla
 * was not readable). Calls are checked by hand meanwhile; an admin turns it back on from "কল রেকর্ডিং".
 */
class CallsNight
{
    public const SETTING = 'calls_night';

    public static function on(): bool
    {
        return (bool) (AppSetting::get(self::SETTING)['on'] ?? false);
    }

    public static function set(bool $on): void
    {
        AppSetting::put(self::SETTING, ['on' => $on], auth()->user());
    }
}
