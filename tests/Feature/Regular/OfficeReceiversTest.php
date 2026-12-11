<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Jobs\SendOfficeDropCode;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\Post;
use App\Models\TripFare as TripFareRow;
use App\Models\User;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\OfficeDrops;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** F182 (owner, 11 Dec): one receiver per office trip; their discount or pay shared by the rest of the trip. */
class OfficeReceiversTest extends TestCase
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
        $this->area = Area::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create(['name' => 'করিম']);
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
        $this->office = Company::create(['name' => 'GP House', 'address' => 'বসুন্ধরা', 'area_id' => $this->area->id, 'contact_user_id' => User::factory()->create()->id]);
        $this->office->location = GeoPoint::make(23.8000, 90.4250);
        $this->office->save();
    }

    private function cook(float $north, int $plates, bool $receiver = false): Customer
    {
        $k = Kitchen::factory()->approved()->at(23.8000 + $north / 111195, 90.4250)->create(['area_id' => $this->area->id, 'daily_plates' => 20]);
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'company_id' => $this->office->id, 'status' => CustomerStatus::Waiting,
            'meal_slots' => ['lunch'], 'plates' => $plates, 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each', 'is_receiver' => $receiver]);
        app(PairCustomer::class)($c, $k, $this->shahidar, $this->admin);
        app(BookingPlanner::class)->bookForPost(Post::factory()->create(['kitchen_id' => $k->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => $plates, 'plates_left' => $plates, 'price_paisa' => 16000]));

        return $c;
    }

    private function box(Customer $c): Order
    {
        return Order::where('customer_id', $c->id)->sole();
    }

    public function test_a_team_receiver_gets_twenty_percent_off_and_the_rest_share_it(): void
    {
        $this->office->update(['receive_mode' => 'team_discount']);
        $r = $this->cook(1000, 1, true);
        $a = $this->cook(1200, 2);
        $b = $this->cook(1400, 2);
        $drop = OfficeDrop::sole();
        $this->assertSame($r->id, $drop->receiver_customer_id);
        Queue::assertPushed(SendOfficeDropCode::class, fn ($j) => $j->dropId === $drop->id);

        // The receiver's box: 20% of (food + delivery), rounded to a taka; the other 4 plates share it.
        $rb = $this->box($r);
        $off = (int) round(($rb->food_paisa + $rb->delivery_fee_paisa) * 0.2 / 100) * 100;
        $this->assertSame(-$off, $rb->receiver_paisa);
        $per = (int) ceil($off / 4 / 100) * 100;
        $this->assertSame([2 * $per, 2 * $per], [$this->box($a)->receiver_paisa, $this->box($b)->receiver_paisa]);

        // Handed over: it stays, and nothing is owed.
        foreach ([$r, $a, $b] as $c) {
            app(OfficeDrops::class)->pickup($drop, $this->box($c)->kitchen, $this->shahidar, null);
        }
        app(OfficeDrops::class)->deliver($drop, $this->shahidar, null);
        // The real fare is set at the office, and the receiver's share with it.
        $rb = $this->box($r);
        $this->assertSame(-((int) round(($rb->food_paisa + $rb->delivery_fee_paisa) * 0.2 / 100) * 100), $rb->receiver_paisa);
        $this->assertGreaterThanOrEqual(0, (int) Order::sum('receiver_paisa')); // the others cover the discount
        $this->assertSame(0, TripFareRow::sole()->receiver_pay_paisa);
    }

    public function test_every_trip_gets_one_of_the_team_who_receives(): void
    {
        config(['dawat.rounds.road_factor' => 1.0]);
        $this->office->update(['receive_mode' => 'team_free']);
        // Two receivers north, none south: the sweep would give the north trip both.
        $n1 = $this->cook(1000, 4, true);
        $n2 = $this->cook(1100, 4, true);
        $this->cook(-1000, 4);
        $this->cook(-1100, 4);
        $drops = OfficeDrop::orderBy('trip')->get();
        $this->assertCount(2, $drops);
        $this->assertEqualsCanonicalizing([$n1->id, $n2->id], $drops->pluck('receiver_customer_id')->all());
        // No discount without "team_discount".
        $this->assertSame([0], Order::pluck('receiver_paisa')->unique()->values()->all());
    }

    public function test_an_office_person_paid_by_dawat_and_the_area_manager_sets_it_up(): void
    {
        $a = $this->cook(1000, 2);
        $b = $this->cook(1200, 3);
        $drop = OfficeDrop::sole();

        // Default: someone of the office, nothing to pay.
        $this->actingAs($this->shahidar, 'sanctum')->getJson('/api/v1/shahidar/today')->assertOk()
            ->assertJsonPath('data.office_drops.0.receive.mode', 'office_free');

        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/drops/{$drop->id}/receiver", ['mode' => 'office_paid', 'name' => 'রহিম (পিয়ন)', 'phone' => '01800000009'])
            ->assertOk()->assertJsonPath('data.receive.name', 'রহিম (পিয়ন)')->assertJsonPath('data.receive.phone', '01800000009');

        // 20% of an average plate, shared by all 5 plates.
        $orders = Order::all();
        $avg = $orders->sum(fn ($o) => $o->food_paisa + $o->delivery_fee_paisa) / 5;
        $pay = (int) round($avg * 0.2 / 100) * 100;
        $per = (int) ceil($pay / 5 / 100) * 100;
        $this->assertSame([2 * $per, 3 * $per], [$this->box($a)->receiver_paisa, $this->box($b)->receiver_paisa]);

        foreach ([$a, $b] as $c) {
            app(OfficeDrops::class)->pickup($drop, $this->box($c)->kitchen, $this->shahidar, null);
        }
        app(OfficeDrops::class)->deliver($drop, $this->shahidar, null);
        $avg = Order::all()->sum(fn ($o) => $o->food_paisa + $o->delivery_fee_paisa) / 5;
        $this->assertSame((int) round($avg * 0.2 / 100) * 100, TripFareRow::sole()->receiver_pay_paisa);
    }

    public function test_a_trip_is_handed_to_another_rider_of_the_area(): void
    {
        $this->cook(1000, 2);
        $drop = OfficeDrop::sole();
        $other = User::factory()->create(['name' => 'জসিম']);
        $other->assignRole(Roles::SHAHIDAR);
        $other->shahidarAreas()->attach($this->area);
        $stranger = User::factory()->create();
        $stranger->assignRole(Roles::SHAHIDAR);

        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/drops/{$drop->id}/rider", ['shahidar_id' => $stranger->id])->assertUnprocessable();
        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/drops/{$drop->id}/rider", ['shahidar_id' => $other->id])->assertOk();
        $this->assertSame([$other->id], Order::pluck('shahidar_id')->unique()->values()->all());
        $this->actingAs($other, 'sanctum')->getJson('/api/v1/shahidar/today')->assertOk()->assertJsonPath('data.office_drops.0.id', $drop->id);
    }
}
