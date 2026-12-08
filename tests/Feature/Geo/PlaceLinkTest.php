<?php

namespace Tests\Feature\Geo;

use App\Support\Geo\Geocoder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 8 Dec: a shared place link whose address has no coordinates, and a dropped connection. */
class PlaceLinkTest extends TestCase
{
    private const PLACE = 'https://www.google.com/maps/place/GP+House,+Dhaka/data=!4m2!3m1!1s0x3755c64c9a169171:0xf09a272ed7f3e095!18m1!1e1?entry=gps';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_a_place_link_is_read_from_the_desktop_page(): void
    {
        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (str_starts_with($url, 'https://maps.app.goo.gl/')) {
                return Http::response('', 302, ['Location' => self::PLACE]);
            }
            if (str_contains($request->header('User-Agent')[0] ?? '', 'Windows')) {
                return Http::response('<script>window.APP_INITIALIZATION_STATE=[[[2391.5,90.4234567,23.7799876],[0,0,0]]</script>');
            }

            return Http::response('<html>phone page without a map</html>');
        });

        $p = app(Geocoder::class)->point('https://maps.app.goo.gl/g38iSu6brBwNKYW89');
        $this->assertNotNull($p);
        $this->assertEqualsWithDelta(23.7799876, $p->lat, 0.000001);
        $this->assertEqualsWithDelta(90.4234567, $p->lng, 0.000001);
    }

    public function test_a_dropped_connection_is_tried_again(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('cURL error 35: Recv failure: Connection reset by peer');
            }

            return Http::response('<meta content="https://www.google.com/maps/place/Badda/@23.7812345,90.4256789,17z">');
        });

        $p = app(Geocoder::class)->point('https://maps.app.goo.gl/AbCdEfGh123456789');
        $this->assertNotNull($p);
        $this->assertEqualsWithDelta(23.7812345, $p->lat, 0.000001);
        $this->assertSame(2, $calls);
    }

    public function test_a_place_page_that_loads_its_point_later(): void
    {
        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (str_starts_with($url, 'https://maps.app.goo.gl/')) {
                return Http::response('', 302, ['Location' => self::PLACE]);
            }
            if (str_contains($url, '/maps/preview/place')) {
                return Http::response(")]}'\n[[\"0x3755c64c9a169171\",[null,null,23.8136123,90.4247456],\"GP House\"]]");
            }
            if (str_contains($request->header('User-Agent')[0] ?? '', 'Windows')) {
                return Http::response('<html><head><link href="/maps/preview/place?authuser=0&amp;hl=en&amp;q=GP+House%2C+Dhaka&amp;pb=%211m15" as="fetch"></head></html>');
            }

            return Http::response('<html>mapslite</html>');
        });

        $p = app(Geocoder::class)->point('https://maps.app.goo.gl/g38iSu6brBwNKYW89');
        $this->assertNotNull($p);
        $this->assertEqualsWithDelta(23.8136123, $p->lat, 0.000001);
        $this->assertEqualsWithDelta(90.4247456, $p->lng, 0.000001);
    }
}
