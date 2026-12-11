<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\PostStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Delivery\HomeTrips;
use App\Services\Orders\BookingPlanner;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** F180 (owner, 11 Dec): a home box and a one-off order are trips of their own on the same fare (৳100 at least). */
class HomeTripsTest extends TestCase
{
    use RefreshDatabase;

    private Kitchen $kitchen;

    private User $shahidar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.orders.sms' => false, 'dawat.rounds.router' => 'straight', 'dawat.rounds.road_factor' => 1.0]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', 'Asia/Dhaka'));
        $area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8000, 90.4250)->create(['area_id' => $area->id, 'daily_plates' => 10, 'allow_order' => true]);
        $this->shahidar = User::factory()->create();
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($area);
    }

    private function livePost(int $taka = 150): Post
    {
        return Post::factory()->create(['kitchen_id' => $this->kitchen->id, 'meal_slot' => MealSlot::Lunch, 'status' => PostStatus::Live,
            'plates_total' => 6, 'plates_left' => 6, 'price_paisa' => $taka * 100]);
    }

    public function test_a_home_box_pays_its_own_trip_by_road_from_the_cook(): void
    {
        $near = Customer::factory()->create(['area_id' => $this->kitchen->area_id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        $near->location = GeoPoint::make(23.8000 + 1000 / 111195, 90.4250); // 1 km
        $near->save();
        $far = Customer::factory()->create(['area_id' => $this->kitchen->area_id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 2, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        $far->location = GeoPoint::make(23.8000 + 4000 / 111195, 90.4250); // 4 km
        $far->save();
        $admin = User::factory()->admin()->create();
        foreach ([$near, $far] as $c) {
            app(PairCustomer::class)($c, $this->kitchen, $this->shahidar, $admin);
        }
        app(BookingPlanner::class)->bookForPost($this->livePost());

        // 1 km: ৳60 + ৳20 + ৳5 = ৳85 → the floor, ৳100.
        $this->assertSame(10000, Order::where('customer_id', $near->id)->value('delivery_fee_paisa'));
        // 4 km: ৳60 + ৳80 + ৳5 = ৳145, over 2 plates → ৳72.5 → ৳73 each.
        $this->assertSame(14600, Order::where('customer_id', $far->id)->value('delivery_fee_paisa'));
    }

    public function test_a_one_off_order_measures_from_the_cook_to_where_the_buyer_is_and_shares_it_by_plate(): void
    {
        $post = $this->livePost();
        $buyer = User::factory()->create(['name' => 'রিনা']);
        // 2.5 km away: ৳60 + ৳50 + ৳5 = ৳115 for the box.
        $at = ['lat' => 23.8000 + 2500 / 111195, 'lng' => 90.4250];

        $feed = $this->getJson('/api/v1/feed?'.http_build_query($at + ['radius' => '3km']))->assertOk()->json('data.0');
        $this->assertSame(11500, $feed['order']['trip_fare_paisa']);
        $this->assertSame(15000 + 11500, $feed['price_paisa']); // one plate carries the trip

        $this->actingAs($buyer, 'sanctum')->postJson("/api/v1/posts/{$post->id}/orders", ['plates' => 2, 'receive' => 'delivery', 'address' => 'বাড়ি ৫, রোড ২'] + $at)
            ->assertCreated()->assertJsonPath('data.total_paisa', 2 * 15000 + 2 * 5800); // ৳57.5 → ৳58 a plate

        // No place given: the floor.
        $this->assertSame(10000, app(HomeTrips::class)->fee($this->kitchen, null, 1));
    }
}
