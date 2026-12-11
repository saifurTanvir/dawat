<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\DeliveryFeesPage;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\Post;
use App\Models\TripFare as TripFareRow;
use App\Models\User;
use App\Services\Delivery\OfficeTrips;
use App\Services\Delivery\TripFare;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\OfficeDrops;
use App\Services\Regular\OfficeRounds;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** F179 (owner, 10 Dec): an office's boxes in trips of 10 plates; each trip's fare shared by its plates. */
class OfficeTripsTest extends TestCase
{
    use RefreshDatabase;

    private User $shahidar;

    private User $admin;

    private Company $office;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.orders.sms' => false, 'dawat.rounds.router' => 'straight', 'dawat.rounds.road_factor' => 1.0]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-24 09:00', 'Asia/Dhaka'));
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create();
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
        $this->office = Company::create(['name' => 'GP House', 'address' => 'বসুন্ধরা', 'area_id' => $this->area->id, 'contact_user_id' => User::factory()->create()->id]);
        $this->office->location = GeoPoint::make(23.8000, 90.4250);
        $this->office->save();
    }

    /** A cook $north metres north of the office (and $east east) with one office customer taking $plates. */
    private function cook(float $north, int $plates, float $east = 0): Kitchen
    {
        $k = Kitchen::factory()->approved()->at(23.8000 + $north / 111195, 90.4250 + $east / 101900)->create(['area_id' => $this->area->id, 'daily_plates' => 20]);
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'company_id' => $this->office->id, 'status' => CustomerStatus::Waiting,
            'meal_slots' => ['lunch'], 'plates' => $plates, 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each']);
        app(PairCustomer::class)($c, $k, $this->shahidar, $this->admin);

        return $k;
    }

    private function postFor(Kitchen $k, int $plates, int $price = 16000): void
    {
        $post = Post::factory()->create(['kitchen_id' => $k->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => $plates, 'plates_left' => $plates, 'price_paisa' => $price]);
        app(BookingPlanner::class)->bookForPost($post);
    }

    public function test_the_fare_formula_with_its_floor_and_ceiling(): void
    {
        // ৳60 + 4 km × ৳20 + 10 houses × ৳5 = ৳190
        $this->assertSame(19000, TripFare::fare(3000, 3000, 10)['fare']);
        $this->assertSame(1000, TripFare::fare(3000, 3000, 10)['first_leg_m']); // the way to the first cook counts 1 km at most
        $this->assertSame(0, TripFare::fare(null, 0, 1)['first_leg_m']);         // no location: nothing
        $this->assertSame(10000, TripFare::fare(null, 500, 1)['fare']);          // at least ৳100
        $this->assertSame(22000, TripFare::fare(1000, 20000, 10)['fare']);       // at most ৳220
        $this->assertSame(1900, TripFare::perPlate(19000, 10));
        $this->assertSame(2800, TripFare::perPlate(19000, 7));                   // ৳27.14 → ৳28
    }

    public function test_one_trip_settles_at_the_office_by_the_shortest_road_not_the_way_he_rode(): void
    {
        $near = $this->cook(1000, 5);   // 1 km north
        $far = $this->cook(2000, 5);    // 2 km north
        $this->postFor($near, 5);
        $this->postFor($far, 5);
        $drop = OfficeDrop::sole();

        // Booked: each plate carries the estimate (way to the first cook counted at 1 km).
        // Best order: far → near → office = 2 km road, + 1 km first leg = 3 km → 60 + 60 + 10 = ৳130 → ৳13 a plate.
        $this->assertSame(13000, app(OfficeTrips::class)->estimate($drop)['fare']);
        $this->assertSame([6500], Order::pluck('delivery_fee_paisa')->unique()->values()->all()); // 5 plates × ৳13

        // He sets out 300 m north of the far cook, collects near first (the long way), then far.
        app(OfficeRounds::class)->start($drop, $this->shahidar, GeoPoint::make(23.8000 + 2300 / 111195, 90.4250));
        $this->travelTo(now()->addMinutes(10));
        app(OfficeDrops::class)->pickup($drop, $near, $this->shahidar, null);
        $this->travelTo(now()->addMinutes(10));
        app(OfficeDrops::class)->pickup($drop, $far, $this->shahidar, null);
        app(OfficeDrops::class)->deliver($drop, $this->shahidar, null);

        // Paid as the best order: 0.3 km to far, 1 km to near, 1 km to the office → 2.3 km → 60 + 46 + 10 = ৳116.
        $trip = TripFareRow::sole();
        $this->assertSame([300, 2000, 2, 11600], [$trip->first_leg_m, $trip->route_m, $trip->stops, $trip->fare_paisa]);
        $this->assertSame(1200, $trip->per_plate_paisa); // ৳11.6 → ৳12
        $this->assertSame([6000], Order::pluck('delivery_fee_paisa')->unique()->values()->all());
        $this->assertSame(OrderStatus::Delivered, Order::first()->status);
    }

    public function test_more_than_ten_plates_go_in_two_trips_by_direction_with_one_code(): void
    {
        $n1 = $this->cook(1000, 4);
        $n2 = $this->cook(1500, 4);
        $s1 = $this->cook(-1000, 4);
        $s2 = $this->cook(-1500, 4);
        foreach ([$n1, $n2, $s1, $s2] as $k) {
            $this->postFor($k, 4);
        }

        $drops = OfficeDrop::orderBy('trip')->get();
        $this->assertCount(2, $drops);
        $this->assertSame($drops[0]->code_hash, $drops[1]->code_hash);
        $byTrip = fn (Kitchen $k) => Order::where('kitchen_id', $k->id)->value('office_drop_id');
        $this->assertSame($byTrip($n1), $byTrip($n2));
        $this->assertSame($byTrip($s1), $byTrip($s2));
        $this->assertNotSame($byTrip($n1), $byTrip($s1));

        // A box cancelled: its trip's estimate is for fewer plates.
        $before = Order::where('kitchen_id', $n1->id)->value('delivery_fee_paisa');
        app(BookingPlanner::class)->cancel(Order::where('kitchen_id', $n2->id)->sole(), 'customer');
        $this->assertGreaterThan($before, Order::where('kitchen_id', $n1->id)->value('delivery_fee_paisa'));
    }

    public function test_the_customer_sees_tomorrows_price_as_an_estimate(): void
    {
        $k = $this->cook(1000, 1);
        $c = Customer::sole();
        $this->travelTo(Carbon::parse('2026-11-24 20:00', 'Asia/Dhaka'));
        $this->actingAs($k->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ', 'price_taka' => 160])->assertOk();

        // One plate alone: ৳60 + (1 km to her, counted at most + 1 km to the office) × ৳20 + ৳5 = ৳105.
        $meal = $this->actingAs($c->user, 'sanctum')->getJson('/api/v1/my/meals')->assertOk()->json('data.tomorrow.meals.0');
        $this->assertTrue($meal['estimate']);
        $this->assertSame(160 + 105, $meal['price_taka']);
    }

    public function test_the_admin_sets_the_trip_fare(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(DeliveryFeesPage::class)->assertOk()
            ->callAction('tripFare', ['base' => 50, 'per_km' => 25, 'per_stop' => 5, 'first_leg_max_m' => 800, 'min' => 90, 'max' => 250, 'trip_plates' => 8, 'receiver_pct' => 15])
            ->assertHasNoActionErrors();
        $this->assertSame(['base' => 5000, 'per_km' => 2500, 'per_stop' => 500, 'first_leg_max_m' => 800, 'min' => 9000, 'max' => 25000, 'trip_plates' => 8, 'receiver_pct' => 15], TripFare::settings());
    }
}
