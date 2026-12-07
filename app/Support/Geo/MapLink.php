<?php

namespace App\Support\Geo;

/**
 * F55: reads a point from what an admin pastes — "23.78, 90.42", a Google Maps
 * link (…/@23.78,90.42,17z or ?q=23.78,90.42) or a WhatsApp location link.
 *
 * F157: also the forms Google uses for a shared *place* — "!3d23.78!4d90.42" (the pin
 * itself, preferred over "@…", which is only where the map was looking), "center=" /
 * "markers=" in the page's preview picture, and the "[[[zoom, lng, lat]" the page
 * starts from. Every candidate is tried until one lies in Bangladesh.
 */
final class MapLink
{
    private const PATTERNS = [
        // The dropped pin / the place itself.
        '/!3d(-?\d{1,2}\.\d{3,})!4d(-?\d{2,3}\.\d{3,})/',
        // Query parameters that carry a point: ?q=, query=, ll=, center=, markers=, destination= …
        '/(?:[?&;](?:q|query|ll|sll|center|markers|destination|daddr|saddr)=)(?:loc:)?\s*(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{2,3}\.\d{3,})/',
        // Where the map is looking.
        '/@(-?\d{1,2}\.\d{3,}),(-?\d{2,3}\.\d{3,})/',
        // Plain "lat, lng" anywhere.
        '/(?<![\d.])(-?\d{1,2}\.\d{2,})\s*,\s*(-?\d{2,3}\.\d{2,})/',
    ];

    public static function parse(?string $text): ?GeoPoint
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $text = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $text = str_replace(['\\u003d', '\\u0026', '\\/'], ['=', '&', '/'], urldecode(urldecode($text)));

        foreach (self::PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $all, PREG_SET_ORDER)) {
                foreach ($all as $m) {
                    if ($point = self::inBangladesh((float) $m[1], (float) $m[2])) {
                        return $point;
                    }
                }
            }
        }

        // A Google Maps page starts from "[[[zoom, lng, lat]" — longitude first.
        if (preg_match_all('/\[\[\[\d+(?:\.\d+)?,(-?\d{2,3}\.\d{3,}),(-?\d{1,2}\.\d{3,})\]/', $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                if ($point = self::inBangladesh((float) $m[2], (float) $m[1])) {
                    return $point;
                }
            }
        }

        return null;
    }

    /**
     * The place's name in a link that has no coordinates (…/maps/place/Name/… or ?q=Name),
     * to look up by name instead.
     */
    public static function placeName(?string $url): ?string
    {
        $url = urldecode((string) $url);
        if (preg_match('~/maps/(?:place|search)/([^/@?]+)~', $url, $m) || preg_match('~[?&](?:q|query)=([^&]+)~', $url, $m)) {
            $name = trim(str_replace('+', ' ', $m[1]));

            return mb_strlen($name) >= 3 && ! self::parse($name) ? $name : null;
        }

        return null;
    }

    public static function googleMaps(GeoPoint $point): string
    {
        return 'https://www.google.com/maps?q='.$point->lat.','.$point->lng;
    }

    private static function inBangladesh(float $lat, float $lng): ?GeoPoint
    {
        if ($lat < Bangladesh::MIN_LAT || $lat > Bangladesh::MAX_LAT || $lng < Bangladesh::MIN_LNG || $lng > Bangladesh::MAX_LNG) {
            return null;
        }

        return GeoPoint::make($lat, $lng);
    }
}
