<?php

namespace App\Support\Geo;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * F62: turns what someone types or pastes into a point.
 *
 * - "23.78, 90.42", a Google Maps / WhatsApp location link (MapLink)
 * - a short share link (maps.app.goo.gl, goo.gl/maps): followed to the full link
 * - an address: searched with Google (GOOGLE_MAPS_KEY) or, without a key,
 *   OpenStreetMap — in Bangladesh, nearest Dhaka first.
 */
class Geocoder
{
    private const SHORT_HOSTS = ['maps.app.goo.gl', 'goo.gl', 'g.co', 'g.page', 'maps.google.com', 'www.google.com', 'google.com', 'www.google.com.bd', 'google.com.bd', 'maps.google.com.bd'];

    private const BROWSER = 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

    private const DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** For maps:check — what the desktop page gave, when it was asked. */
    public ?array $lastDesktop = null;

    /** Google, the way a browser asks: over IPv4, and a second try when the connection drops. */
    private static function http(string $agent = self::BROWSER): PendingRequest
    {
        return Http::timeout(8)
            ->withOptions(['force_ip_resolve' => 'v4'])
            ->retry(4, 700, fn (Throwable $e) => $e instanceof ConnectionException, throw: true)
            ->withHeaders(['User-Agent' => $agent, 'Accept-Language' => 'en-US,en;q=0.9,bn;q=0.8']);
    }

    /** A point from coordinates or a map link (short links are followed), or null. */
    public function point(?string $text): ?GeoPoint
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if ($point = MapLink::parse($text)) {
            return $point;
        }
        $url = self::mapUrl($text);

        return $url ? $this->follow($url)['point'] : null;
    }

    /** The Google Maps / WhatsApp link inside a text, if there is one. */
    public static function mapUrl(string $text): ?string
    {
        if (! preg_match('~https?://\S+~u', $text, $m)) {
            return null;
        }
        $host = strtolower((string) parse_url($m[0], PHP_URL_HOST));

        return in_array($host, self::SHORT_HOSTS, true) || str_ends_with($host, '.google.com') ? $m[0] : null;
    }

    /**
     * Follows a map link the way a phone's browser does and reads the point from every
     * address on the way and from the page itself (F157).
     *
     * @return array{point: ?GeoPoint, url: ?string, hops: list<string>, status?: int, body?: string}
     */
    public function follow(string $url): array
    {
        $cached = Cache::get('maplink2:'.sha1($url));
        if ($cached) {
            return [...$cached, 'point' => GeoPoint::make($cached['lat'], $cached['lng'])];
        }

        try {
            // 8 Dec: from the server, Google's short-link host sometimes resets the connection
            // (curl error 35) — over IPv6. Ask over IPv4 and try again before giving up.
            $response = self::http()
                ->withOptions(['allow_redirects' => ['max' => 8, 'track_redirects' => true]])
                ->get($url);
        } catch (Throwable $e) {
            Log::info('map link not followed', ['url' => $url, 'error' => $e->getMessage()]);

            return ['point' => null, 'url' => null, 'hops' => [], 'status' => 0, 'body' => $e->getMessage()];
        }

        $hops = array_values(array_filter([...explode(', ', (string) $response->header('X-Guzzle-Redirect-History')), (string) $response->effectiveUri()]));
        $body = mb_substr($response->body(), 0, 3_000_000);

        // Some short links answer with a page that sends the browser on (meta refresh or a
        // script) instead of a redirect: follow that address once.
        if (! MapLink::parse(end($hops) ?: '') && preg_match('~(?:http-equiv="refresh"[^>]*url=|location(?:\.href)?\s*=\s*["\'])(https://(?:www\.|maps\.)?google\.[a-z.]+/maps[^"\'<>\s]*)~i', $body, $m)) {
            $next = html_entity_decode(str_replace(['\\/', '\\u0026', '\\u003d'], ['/', '&', '='], $m[1]));
            $hops[] = $next;
            try {
                $body = mb_substr(self::http()->get($next)->body(), 0, 3_000_000);
            } catch (Throwable) {
                // the address itself may still carry the point
            }
        }

        $point = null;
        foreach (array_reverse($hops) as $hop) {
            if ($point = MapLink::parse($hop)) {
                break;
            }
        }
        $point ??= MapLink::parse($body);
        $final = end($hops) ?: null;

        // A shared *place* ("…/maps/place/GP+House,+Dhaka/data=!4m2…") has no coordinates in
        // its address, and the phone page builds the map in script. The desktop page carries
        // the place's point ("[[[zoom, lng, lat]" or a static-map "center=").
        if (! $point && $final && str_contains($final, '/maps/place/')) {
            try {
                // A server in Europe is sent to Google's cookie-consent page first; say "already answered".
                $desk = self::http(self::DESKTOP)
                    ->withHeaders(['Cookie' => 'CONSENT=YES+cb; SOCS=CAESEwgDEgk0ODE3Nzk3MjQaAmVuIAEaBgiA_LyaBg'])
                    ->get($final.(str_contains($final, '?') ? '&' : '?').'hl=en');
                $deskBody = mb_substr($desk->body(), 0, 3_000_000);
                $point = MapLink::parse($deskBody);
                // The page itself holds no numbers: it loads the place from "/maps/preview/place?…"
                // (named in its <link>). That answer has the point as "[null,null,lat,lng]".
                if (! $point && preg_match('~href="(/maps/preview/place\?[^"]+)"~', $deskBody, $pm)) {
                    $preview = self::http(self::DESKTOP)
                        ->withHeaders(['Cookie' => 'CONSENT=YES+cb; SOCS=CAESEwgDEgk0ODE3Nzk3MjQaAmVuIAEaBgiA_LyaBg'])
                        ->get('https://www.google.com'.html_entity_decode($pm[1]))->body();
                    if (preg_match('/\[null,null,(-?\d{1,2}\.\d{3,}),(-?\d{2,3}\.\d{3,})\]/', $preview, $pp)) {
                        $point = MapLink::parse($pp[1].','.$pp[2]);
                    }
                    $point ??= MapLink::parse(mb_substr($preview, 0, 200_000));
                    $deskBody .= "\n--- preview ---\n".mb_substr($preview, 0, 20_000);
                }
                $this->lastDesktop = ['status' => $desk->status(), 'url' => (string) $desk->effectiveUri(), 'body' => $deskBody];
            } catch (Throwable) {
                // the name below is still looked up
            }
        }

        if ($point) {
            Cache::put('maplink2:'.sha1($url), ['lat' => $point->lat, 'lng' => $point->lng, 'url' => $final, 'hops' => $hops], now()->addDays(30));
        } else {
            Log::info('map link has no point', ['url' => $url, 'final' => $final, 'status' => $response->status()]);
        }

        return ['point' => $point, 'url' => $final, 'hops' => $hops, 'status' => $response->status(), 'body' => mb_substr($body, 0, 600)];
    }

    /**
     * Places matching an address, or the one point a link/coordinates give.
     *
     * @return list<array{label: string, lat: float, lng: float}>
     */
    public function search(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 3) {
            return [];
        }
        if ($point = MapLink::parse($query)) {
            return [['label' => 'লিংকের জায়গা', 'lat' => $point->lat, 'lng' => $point->lng]];
        }
        if ($url = self::mapUrl($query)) {
            $followed = $this->follow($url);
            if ($followed['point']) {
                return [['label' => 'লিংকের জায়গা', 'lat' => $followed['point']->lat, 'lng' => $followed['point']->lng]];
            }
            // F157: a shared place with no numbers in it — look its name up instead, and let
            // the admin check the pin on the map.
            $name = MapLink::placeName($followed['url'] ?? '');

            return $name ? array_map(fn (array $r) => [...$r, 'label' => 'নাম থেকে খোঁজা (পিন মিলিয়ে নিন): '.$r['label']], $this->search($name)) : [];
        }

        return Cache::remember('geocode:'.sha1(mb_strtolower($query)), now()->addDays(7), function () use ($query) {
            try {
                return filled(config('services.google_maps.key')) ? $this->google($query) : $this->osm($query);
            } catch (Throwable $e) {
                Log::warning('geocode failed', ['error' => $e->getMessage()]);

                return [];
            }
        });
    }

    private function google(string $query): array
    {
        $json = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', [
            'address' => $query,
            'components' => 'country:BD',
            'bounds' => '23.66,90.32|23.90,90.51',
            'language' => 'bn',
            'key' => config('services.google_maps.key'),
        ])->json();

        return collect($json['results'] ?? [])->take(5)->map(fn ($r) => [
            'label' => $r['formatted_address'] ?? $query,
            'lat' => (float) $r['geometry']['location']['lat'],
            'lng' => (float) $r['geometry']['location']['lng'],
        ])->filter(fn ($r) => self::inBangladesh($r['lat'], $r['lng']))->values()->all();
    }

    private function osm(string $query): array
    {
        $rows = Http::timeout(8)->withHeaders(['User-Agent' => 'Dawat/1.0 (https://dawat.cloud)'])
            ->get('https://nominatim.openstreetmap.org/search', [
                'q' => $query,
                'format' => 'jsonv2',
                'countrycodes' => 'bd',
                'viewbox' => '90.32,23.90,90.51,23.66',
                'limit' => 5,
                'accept-language' => 'bn,en',
            ])->json();

        return collect(is_array($rows) ? $rows : [])->map(fn ($r) => [
            'label' => $r['display_name'] ?? $query,
            'lat' => (float) $r['lat'],
            'lng' => (float) $r['lon'],
        ])->filter(fn ($r) => self::inBangladesh($r['lat'], $r['lng']))->values()->all();
    }

    private static function inBangladesh(float $lat, float $lng): bool
    {
        return $lat >= Bangladesh::MIN_LAT && $lat <= Bangladesh::MAX_LAT && $lng >= Bangladesh::MIN_LNG && $lng <= Bangladesh::MAX_LNG;
    }
}
