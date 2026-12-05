<?php

namespace App\Services\Money;

use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Order;
use App\Services\Geo\LaunchZones;

/**
 * Owner, 3 Dec: the customer's delivery charge per plate is set in three places —
 * for everyone, for a zone (LaunchZones), or for one area. The most particular
 * one wins: the area's own, else its zone's, else everyone's. An area in two
 * zones takes the first zone (in LaunchZones order) that has a charge.
 */
final class DeliveryFees
{
    public const KEY = 'delivery_fees';

    public const SOURCE_LABELS = ['area' => 'এলাকার নিজের', 'zone' => 'জোনের', 'global' => 'সবার জন্য'];

    /** @return array{paisa: int, source: string, zone: ?string} */
    /** Taka typed by the admin → paisa. A part taka rounds up (৳১২.৫ → ৳১৩), as the owner asked. */
    public static function fromTaka(mixed $taka): int
    {
        return (int) ceil((float) $taka) * 100;
    }

    public static function rule(?Area $area): array
    {
        if ($area && $area->delivery_fee_paisa !== null) {
            return ['paisa' => (int) $area->delivery_fee_paisa, 'source' => 'area', 'zone' => null];
        }
        $setting = AppSetting::get(self::KEY);
        if ($area) {
            foreach (LaunchZones::GROUPS as $zone => $names) {
                $fee = $setting['zones'][$zone] ?? null;
                if ($fee !== null && in_array($area->name, $names, true)) {
                    return ['paisa' => (int) $fee, 'source' => 'zone', 'zone' => $zone];
                }
            }
        }

        return ['paisa' => (int) ($setting['global'] ?? 0), 'source' => 'global', 'zone' => null];
    }

    /** "৳২০ · জোনের (মিরপুর)" for the admin. */
    public static function text(?Area $area): string
    {
        $r = self::rule($area);

        return '৳'.Order::banglaDigits((string) intdiv($r['paisa'], 100)).' · '.self::SOURCE_LABELS[$r['source']].($r['zone'] ? " ({$r['zone']})" : '');
    }

    /** Per plate, in paisa. */
    public static function forArea(?Area $area): int
    {
        // No area (an old box, a test): nothing, as before.
        return $area ? self::rule($area)['paisa'] : 0;
    }
}
