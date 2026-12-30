<?php

namespace Tests\Feature\Loyalty;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Loyalty\Loyalty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Owner (30 Dec): 10 points a meal; every 5th meal ৳10, ৳20, ৳30, ৳40, then again. */
class LoyaltyTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.loyalty.start' => '2027-01-01']);
        $this->travelTo(Carbon::parse('2027-01-01 08:00', 'Asia/Dhaka'));
        $this->customer = Customer::factory()->create();
        $this->kitchen = Kitchen::factory()->approved()->create();
    }

    private function box(string $date, string $slot = 'lunch', array $extra = []): Order
    {
        return Order::create([
            'customer_id' => $this->customer->id, 'kitchen_id' => $this->kitchen->id, 'status' => OrderStatus::Booked,
            'service_date' => $date, 'seq' => (int) Order::max('seq') + 1, 'meal_slot' => $slot, 'plates' => 1,
            'food_paisa' => 12000, 'delivery_fee_paisa' => 2000, 'payment_method' => 'cash', 'title' => 'ভাত, ডাল', ...$extra,
        ]);
    }

    public function test_the_cycle(): void
    {
        $this->assertSame([0, 0, 0, 0, 1000, 0, 0, 0, 0, 2000], array_map(fn ($n) => Loyalty::discountFor($n), range(1, 10)));
        $this->assertSame([3000, 4000, 1000, 2000, 3000, 4000, 1000], array_map(fn ($n) => Loyalty::discountFor($n), [15, 20, 25, 30, 35, 40, 45]));
    }

    public function test_every_fifth_meal_is_cheaper_and_a_cancel_moves_it(): void
    {
        $boxes = collect(range(0, 5))->map(fn ($d) => $this->box(Carbon::parse('2027-01-01')->addDays($d)->toDateString()));
        $fresh = fn () => $boxes->map(fn (Order $o) => $o->fresh());

        $b = $fresh();
        $this->assertSame([1, 2, 3, 4, 5, 6], $b->pluck('loyalty_no')->all());
        $this->assertSame(1000, $b[4]->loyalty_paisa);
        $this->assertSame(-1000, $b[4]->offer_paisa);
        $this->assertSame(13000, $b[4]->totalPaisa()); // ৳১৪০ − ৳১০
        $this->assertSame(0, $b[3]->offer_paisa);

        // The 2nd meal is cancelled: the 6th box is the 5th meal now.
        $b[1]->update(['status' => OrderStatus::Cancelled]);
        $b = $fresh();
        $this->assertNull($b[1]->loyalty_no);
        $this->assertSame(0, $b[4]->loyalty_paisa);
        $this->assertSame(0, $b[4]->offer_paisa);
        $this->assertSame(1000, $b[5]->loyalty_paisa);
        $this->assertSame(-1000, $b[5]->offer_paisa);
    }

    public function test_points_when_a_meal_arrives_and_nothing_before_the_start(): void
    {
        $old = $this->box('2026-12-31');
        $a = $this->box('2027-01-01');
        $b = $this->box('2027-01-01', 'dinner');
        $this->assertNull($old->fresh()->loyalty_no);
        $this->assertSame([1, 2], [$a->fresh()->loyalty_no, $b->fresh()->loyalty_no]);

        $a->fresh()->update(['status' => OrderStatus::Delivered]);
        $old->fresh()->update(['status' => OrderStatus::Delivered]);
        $s = Loyalty::summary($this->customer->user_id);
        $this->assertSame(10, $s['points']);
        $this->assertSame(1, $s['meals']);
        $this->assertSame(5, $s['next_no']);
        $this->assertSame(3, $s['next_in']);
        $this->assertSame(1000, $s['next_paisa']);
    }

    public function test_a_paid_box_keeps_its_discount_and_feed_buyers_count_too(): void
    {
        $buyer = User::factory()->create();
        $mk = fn (string $date) => Order::create([
            'buyer_id' => $buyer->id, 'kitchen_id' => $this->kitchen->id, 'status' => OrderStatus::Booked, 'service_date' => $date,
            'seq' => (int) Order::max('seq') + 1, 'meal_slot' => 'lunch', 'plates' => 1, 'food_paisa' => 500, 'delivery_fee_paisa' => 0, 'payment_method' => 'cash',
        ]);
        $boxes = collect(range(0, 4))->map(fn ($d) => $mk(Carbon::parse('2027-01-01')->addDays($d)->toDateString()));
        $fifth = $boxes[4]->fresh();
        $this->assertSame(500, $fifth->loyalty_paisa); // never more than the food
        $this->assertSame(0, $fifth->totalPaisa());

        $fifth->forceFill(['status' => OrderStatus::Delivered, 'paid_at' => now()])->save();
        $boxes[0]->fresh()->update(['status' => OrderStatus::Cancelled]);
        $this->assertSame(500, $fifth->fresh()->loyalty_paisa);
        $this->assertSame(4, $fifth->fresh()->loyalty_no);
    }

    public function test_the_app_gets_it(): void
    {
        collect(range(0, 4))->each(fn ($d) => $this->box(Carbon::parse('2027-01-01')->addDays($d)->toDateString()));
        $this->actingAs($this->customer->user)->getJson('/api/v1/my/loyalty')->assertOk()
            ->assertJsonPath('data.booked', 5)->assertJsonPath('data.next_no', 10)->assertJsonPath('data.next_paisa', 2000);
    }
}
