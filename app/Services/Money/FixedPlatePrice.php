<?php

namespace App\Services\Money;

use App\Models\AppSetting;
use App\Models\Kitchen;

/**
 * Owner (30 Dec): cooks no longer name a price — they only send what they will cook, and the plate costs
 * one price set by Dawat (৳200 to start; admin → "গৃহিণীর ফি ও কাটা" → "ঠিক করা দাম"). A cook who must name
 * her own price has "নিজে দাম বলবেন" turned on (kitchens.sets_price, off for everyone by default).
 * The post's price is this plate price; the box share and delivery are added for the customer as before,
 * and her own share comes off it as before.
 */
final class FixedPlatePrice
{
    public const KEY = 'fixed_plate_price';

    public const DEFAULT_PAISA = 20000;

    public static function paisa(): int
    {
        return max(100, (int) (AppSetting::get(self::KEY)['paisa'] ?? self::DEFAULT_PAISA));
    }

    public static function applies(Kitchen $kitchen): bool
    {
        return ! $kitchen->sets_price;
    }

    /** The price this cook's plate goes out at: Dawat's price, or (if she names her own) what she said. */
    public static function for(Kitchen $kitchen, ?int $herPaisa): ?int
    {
        return self::applies($kitchen) ? self::paisa() : $herPaisa;
    }
}
