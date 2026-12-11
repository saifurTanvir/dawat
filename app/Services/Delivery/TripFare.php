<?php

namespace App\Services\Delivery;

use App\Models\AppSetting;
use App\Models\Order;
use App\Models\User;

/**
 * F179 (owner, 10 Dec): what one delivery trip costs — and so what the rider earns
 * and the customers on it pay between them.
 *
 *   base + per km × (first leg + route) + per stop × houses, kept between min and max
 *
 * The first leg (from where the rider set out to the first cook) counts at most
 * first_leg_max_m; without the phone's location it counts nothing. The route is
 * cook → cook → … → office by the shortest road. Every number is the admin's.
 */
final class TripFare
{
    public const KEY = 'trip_fare';

    /** Paisa, metres, plates. */
    public const DEFAULTS = [
        'base' => 6000,
        'per_km' => 2000,
        'per_stop' => 500,
        'first_leg_max_m' => 1000,
        'min' => 10000,
        'max' => 22000,
        'trip_plates' => 10,
        'receiver_pct' => 20,
    ];

    public const LABELS = [
        'base' => 'বেস ভাড়া (৳)',
        'per_km' => 'প্রতি কিলোমিটার (৳)',
        'per_stop' => 'প্রতি গৃহিণীর বাড়ি (৳)',
        'first_leg_max_m' => 'রাইডার থেকে প্রথম গৃহিণী — সর্বোচ্চ কত মিটার ধরা হবে',
        'min' => 'এক ট্রিপে কমপক্ষে (৳)',
        'max' => 'এক ট্রিপে সর্বোচ্চ (৳)',
        'trip_plates' => 'এক ট্রিপে সর্বোচ্চ প্লেট',
        'receiver_pct' => 'রিসিভারের ছাড় / পাওনা (%)',
    ];

    /** Keys typed in taka on the admin form. */
    public const TAKA_KEYS = ['base', 'per_km', 'per_stop', 'min', 'max'];

    /** @return array<string, int> */
    public static function settings(): array
    {
        $s = AppSetting::get(self::KEY);
        $out = [];
        foreach (self::DEFAULTS as $k => $v) {
            $out[$k] = isset($s[$k]) ? (int) $s[$k] : $v;
        }

        return $out;
    }

    public static function get(string $key): int
    {
        return self::settings()[$key];
    }

    /** @param array<string, int> $values paisa / metres / plates */
    public static function save(array $values, ?User $by): void
    {
        $clean = [];
        foreach (self::DEFAULTS as $k => $v) {
            $clean[$k] = max(0, (int) ($values[$k] ?? $v));
        }
        $clean['trip_plates'] = max(1, $clean['trip_plates']);
        $clean['receiver_pct'] = min(100, $clean['receiver_pct']);
        $clean['max'] = max($clean['max'], $clean['min']);
        AppSetting::put(self::KEY, $clean, $by);
    }

    /**
     * @param  ?int  $firstLegM  metres from where he set out to the first cook; null = unknown (counts 0)
     * @return array{first_leg_m: int, route_m: int, stops: int, raw: int, fare: int}
     */
    public static function fare(?int $firstLegM, int $routeM, int $stops): array
    {
        $s = self::settings();
        $first = $firstLegM === null ? 0 : min(max(0, $firstLegM), $s['first_leg_max_m']);
        $raw = $s['base'] + (int) round(($first + max(0, $routeM)) / 1000 * $s['per_km']) + max(0, $stops) * $s['per_stop'];

        return ['first_leg_m' => $first, 'route_m' => max(0, $routeM), 'stops' => $stops, 'raw' => $raw, 'fare' => min($s['max'], max($s['min'], $raw))];
    }

    /** Each plate's share, rounded up to a whole taka. */
    public static function perPlate(int $farePaisa, int $plates): int
    {
        return (int) ceil($farePaisa / max(1, $plates) / 100) * 100;
    }

    /** "৳৬০ + কিমি ৳২০ + বাড়ি ৳৫, কমপক্ষে ৳১০০, সর্বোচ্চ ৳২২০ · ১০ প্লেট/ট্রিপ" for the admin. */
    public static function text(): string
    {
        $s = self::settings();
        $tk = fn (int $p) => '৳'.Order::banglaDigits((string) intdiv($p, 100));

        return $tk($s['base']).' + প্রতি কিমি '.$tk($s['per_km']).' + প্রতি বাড়ি '.$tk($s['per_stop'])
            .'; প্রথম অংশ সর্বোচ্চ '.Order::banglaDigits((string) $s['first_leg_max_m']).' মিটার; কমপক্ষে '.$tk($s['min']).', সর্বোচ্চ '.$tk($s['max'])
            .' · এক ট্রিপে '.Order::banglaDigits((string) $s['trip_plates']).' প্লেট';
    }
}
