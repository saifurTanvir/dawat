<?php

namespace Tests\Feature\Geo;

use App\Support\Geo\Geocoder;
use App\Support\Geo\MapLink;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** F157: links shared from the Google Maps app for a place or a dropped pin. */
class SharedPlaceLinkTest extends TestCase
{
    public function test_reads_the_pin_before_the_map_view_and_skips_numbers_outside_bangladesh(): void
    {
        $pin = MapLink::parse('https://www.google.com/maps/place/Hossain+Market/@23.7700000,90.4100000,17z/data=!3m1!4b1!4m6!3m5!1s0x3755c7:0x1!8m2!3d23.7865123!4d90.4262456!16s');
        $this->assertEqualsWithDelta(23.7865123, $pin->lat, 0.000001);
        $this->assertEqualsWithDelta(90.4262456, $pin->lng, 0.000001);

        // A zoom like "2192.6,90.42" must not be read as a latitude; the page starts at [zoom, lng, lat].
        $page = MapLink::parse('<script>window.APP_INITIALIZATION_STATE=[[[2192.6,90.4256789,23.7812345],[0,0,0]]]</script>');
        $this->assertEqualsWithDelta(23.7812345, $page->lat, 0.000001);

        $preview = MapLink::parse('<meta content="https://maps.google.com/maps/api/staticmap?center=23.7946%2C90.4143&amp;zoom=15">');
        $this->assertEqualsWithDelta(23.7946, $preview->lat, 0.0001);

        $this->assertNull(MapLink::parse('https://www.google.com/maps/place/Delhi/@28.61,77.20,12z'));
    }

    public function test_place_name_from_a_link_without_numbers(): void
    {
        $this->assertSame('Hossain Market, Uttar Badda', MapLink::placeName('https://maps.google.com/?q=Hossain+Market,+Uttar+Badda&ftid=0x3755:0x1'));
        $this->assertSame('GP House', MapLink::placeName('https://www.google.com/maps/place/GP+House/data=!4m2!3m1!1s0x3755'));
        $this->assertNull(MapLink::placeName('https://maps.google.com/?q=23.78,90.42'));
    }

    public function test_a_short_link_that_redirects_to_a_pin_or_only_to_a_name(): void
    {
        Http::fake([
            'maps.app.goo.gl/Pin123' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/23%C2%B047\'11.4%22N/data=!4m4!3m3!8m2!3d23.7865!4d90.4262?entry=gps']),
            'maps.app.goo.gl/Name456' => Http::response('', 302, ['Location' => 'https://maps.google.com/?q=Hossain+Market,+Uttar+Badda&ftid=0x3755:0x1&entry=gps']),
            'www.google.com/*' => Http::response('<html>no numbers here</html>'),
            'maps.google.com/*' => Http::response('<html>no numbers here</html>'),
            'nominatim.openstreetmap.org/*' => Http::response([['display_name' => 'হোসেন মার্কেট, উত্তর বাড্ডা', 'lat' => '23.7866', 'lon' => '90.4263']]),
        ]);
        $g = app(Geocoder::class);

        $this->assertEqualsWithDelta(23.7865, $g->point('https://maps.app.goo.gl/Pin123')->lat, 0.0001);

        // No numbers anywhere: not a saved location, but the search box finds the place by name.
        $this->assertNull($g->point('https://maps.app.goo.gl/Name456'));
        $found = $g->search('https://maps.app.goo.gl/Name456');
        $this->assertCount(1, $found);
        $this->assertStringContainsString('নাম থেকে খোঁজা', $found[0]['label']);
        $this->assertEqualsWithDelta(23.7866, $found[0]['lat'], 0.0001);
    }

    public function test_a_short_link_that_answers_with_a_page_that_sends_the_browser_on(): void
    {
        Http::fake([
            'maps.app.goo.gl/Page789' => Http::response('<html><head><meta http-equiv="refresh" content="0; url=https://www.google.com/maps/place/X/data=!3d23.7001!4d90.4002"></head></html>'),
            'www.google.com/*' => Http::response('<html></html>'),
        ]);

        $this->assertEqualsWithDelta(23.7001, app(Geocoder::class)->point('https://maps.app.goo.gl/Page789')->lat, 0.0001);
    }
}
