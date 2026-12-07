<?php

namespace Tests\Feature\Regular;

use App\Filament\Pages\RoundRoutes;
use App\Models\Company;
use App\Models\Kitchen;
use App\Models\OfficeDrop;
use App\Models\RoundLeg;
use App\Models\RoundStop;
use App\Models\User;
use App\Services\Routing\OsrmTravel;
use App\Services\Routing\StraightLineTravel;
use App\Services\Routing\TimeFactor;
use App\Services\Routing\TravelTimes;
use App\Support\Geo\GeoPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** F134: our own road router (OSRM) for office rounds, with a cache and a straight-line fallback. */
class RoadRouterTest extends TestCase
{
    use RefreshDatabase;

    private array $pts;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.rounds.router' => 'osrm', 'dawat.rounds.osrm_url' => 'http://osrm.test', 'dawat.rounds.time_factor' => 1.0]);
        Cache::flush();
        $this->pts = [GeoPoint::make(23.7850, 90.4260), GeoPoint::make(23.7810, 90.4160), GeoPoint::make(23.7800, 90.4250)];
    }

    public function test_road_times_are_used_and_kept_so_the_router_is_asked_once(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['code' => 'Ok', 'durations' => [[0, 300, 120], [310, 0, 250], [130, 240, 0]]])]);
        $this->assertInstanceOf(OsrmTravel::class, app(TravelTimes::class));

        $osrm = app(OsrmTravel::class);
        $this->assertSame([[0, 300, 120], [310, 0, 250], [130, 240, 0]], $osrm->matrix($this->pts));
        $this->assertSame('osrm', $osrm->lastSource);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/table/v1/bike/90.42600,23.78500;90.41600,23.78100;90.42500,23.78000'));

        // Same houses again (in another order): from the cache, no new request.
        $again = app(OsrmTravel::class);
        $this->assertSame([[0, 250], [240, 0]], $again->matrix([$this->pts[1], $this->pts[2]]));
        $this->assertSame('cache', $again->lastSource);
        Http::assertSentCount(1);

        // The time factor learnt from real rounds scales road times.
        config(['dawat.rounds.time_factor' => 1.5]);
        $this->assertSame([[0, 450], [465, 0]], app(OsrmTravel::class)->matrix([$this->pts[0], $this->pts[1]]));

        // F162: one set from the admin wins over the server default.
        TimeFactor::set(2.0);
        $this->assertSame([[0, 600], [620, 0]], app(OsrmTravel::class)->matrix([$this->pts[0], $this->pts[1]]));
        TimeFactor::reset();
        $this->assertSame(1.5, TimeFactor::get());
    }

    public function test_when_the_router_is_down_rounds_use_straight_lines_and_it_is_not_asked_again_for_a_while(): void
    {
        Http::fake(['osrm.test/*' => Http::response('', 502)]);
        $osrm = app(OsrmTravel::class);

        $this->assertSame(app(StraightLineTravel::class)->matrix($this->pts), $osrm->matrix($this->pts));
        $this->assertSame('straight', $osrm->lastSource);
        $this->assertTrue(Cache::has(OsrmTravel::DOWN_KEY));

        app(OsrmTravel::class)->matrix($this->pts);
        Http::assertSentCount(1);
    }

    public function test_a_pair_without_a_road_falls_back_on_its_own(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['code' => 'Ok', 'durations' => [[0, null], [200, 0]]])]);
        $m = app(OsrmTravel::class)->matrix([$this->pts[0], $this->pts[1]]);

        $this->assertSame(app(StraightLineTravel::class)->matrix([$this->pts[0], $this->pts[1]])[0][1], $m[0][1]);
        $this->assertSame(200, $m[1][0]);
    }

    public function test_admin_page_shows_the_router_and_legs(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['code' => 'Ok', 'durations' => [[0, 1], [1, 0]]])]);
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/round-routes')->assertOk()->assertSee('চালু')->assertSee('এখনো কোনো রাউন্ড মাপা হয়নি');

        // Legs with real times: the median ratio and, after 20 legs, a suggested factor.
        $kitchen = Kitchen::factory()->approved()->create(['display_name' => 'রিনার রান্না']);
        $stop = RoundStop::forceCreate(['office_drop_id' => OfficeDrop::forceCreate(['company_id' => Company::create(['name' => 'অফিস', 'address' => 'ঠিকানা', 'area_id' => $kitchen->area_id])->id, 'service_date' => now()->toDateString(), 'meal_slot' => 'lunch'])->id,
            'shahidar_id' => User::factory()->create()->id, 'kitchen_id' => $kitchen->id, 'kind' => 'pickup', 'boxes' => 1]);
        foreach (range(1, 21) as $i) {
            RoundLeg::create(['round_stop_id' => $stop->id, 'shahidar_id' => $stop->shahidar_id, 'kitchen_id' => $kitchen->id, 'kind' => 'pickup', 'from' => 'house',
                'straight_s' => 600, 'road_s' => 500, 'road_source' => 'osrm', 'actual_s' => 650]);
        }
        $this->get('/admin/round-routes')->assertOk()->assertSee('রিনার রান্না')
            ->assertSee('আসল সময় = হিসাবের ১.৩ গুণ')->assertSee('আসল রাউন্ড দেখে প্রস্তাব: ১.৩');

        // F162: the admin sets the factor here — the suggestion in one tap, or by hand.
        Livewire::test(RoundRoutes::class)->assertActionVisible('useSuggestion')->callAction('useSuggestion');
        $this->assertSame(1.3, TimeFactor::get());
        $this->assertTrue(TimeFactor::isSet());
        Livewire::test(RoundRoutes::class)->assertActionHidden('useSuggestion')
            ->callAction('setFactor', ['factor' => 1.6])->assertHasNoActionErrors();
        $this->assertSame(1.6, TimeFactor::get());
        Livewire::test(RoundRoutes::class)->callAction('setFactor', ['factor' => 9])->assertHasActionErrors(['factor']);
        $this->assertSame(1.6, TimeFactor::get());

        config(['dawat.rounds.osrm_url' => 'http://down.test']);
        Http::fake(['down.test/*' => Http::response('', 500)]);
        $this->get('/admin/round-routes')->assertOk()->assertSee('পাওয়া যাচ্ছে না');

        $this->actingAs(User::factory()->create());
        $this->get('/admin/round-routes')->assertForbidden();
    }
}
