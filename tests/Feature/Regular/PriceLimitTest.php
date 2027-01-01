<?php

namespace Tests\Feature\Regular;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\PriceProblems;
use App\Jobs\SendOrderSms;
use App\Models\AppNotification;
use App\Models\Area;
use App\Models\Customer;
use App\Models\CxIssue;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Delivery\TripFare;
use App\Services\Money\Offers;
use App\Services\Orders\BookingPlanner;
use App\Services\Otp\OtpPurpose;
use App\Support\AdminFeatures;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

class PriceLimitTest extends TestCase
{
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    private User $shahidar;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        // F180: these tests are about price limits; a home box's trip is kept at a flat ৳20 here.
        TripFare::save(['base' => 2000, 'per_km' => 0, 'per_stop' => 0, 'min' => 0, 'max' => 2000], null);
        $this->travelTo(Carbon::parse('2026-11-08 11:30', 'Asia/Dhaka'));
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2000]);
        $this->kitchen = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->shahidar = User::factory()->create();
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
    }

    private function regular(?int $maxTaka): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'max_price_paisa' => $maxTaka ? $maxTaka * 100 : null]);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, User::factory()->admin()->create());

        return $c->fresh();
    }

    private function postAt(int $taka, int $plates = 4): Post
    {
        $post = Post::factory()->create(['kitchen_id' => $this->kitchen->id, 'meal_slot' => MealSlot::Lunch, 'price_paisa' => $taka * 100, 'plates_total' => $plates, 'plates_left' => $plates]);
        app(BookingPlanner::class)->bookForPost($post);

        return $post->fresh();
    }

    public function test_within_the_limit_books_as_before(): void
    {
        $this->regular(180);
        $this->postAt(150);

        $this->assertSame(OrderStatus::Booked, Order::first()->status);
    }

    /** Owner (19 Dec): an offer holding the plate at the customer's limit books it — no ask, nothing missed. */
    public function test_a_price_cap_offer_books_above_the_limit_without_asking(): void
    {
        $c = $this->regular(120);
        $offer = Offer::create(['name' => 'টানভিনের দাম', 'cap_plate_paisa' => 12000]);
        app(Offers::class)->grant($offer, $c, '2026-11-08', 30, User::factory()->admin()->create());
        $this->postAt(130);

        $o = Order::first();
        $this->assertSame(OrderStatus::Booked, $o->status);
        $this->assertSame(12000, $o->totalPaisa());                   // the customer pays ৳১২০
        $this->assertSame(13000, (int) $o->food_paisa);               // the cook's price untouched
        $this->assertSame(13000 + 2000 + (int) $o->box_customer_paisa - 12000, $o->offerOffPaisa()); // Dawat pays the rest
    }

    public function test_a_price_cap_counts_per_plate_and_lets_nothing_off_below_it(): void
    {
        $offer = Offer::create(['name' => 'সর্বোচ্চ ৳১২০', 'cap_plate_paisa' => 12000]);
        $this->assertSame(0, $offer->offPerPlate(9000, 2000, 1000));          // ৳১১০ — under the cap
        $this->assertSame(3900, $offer->offPerPlate(13900, 1000, 1000));      // ৳১৫৯ → ৳১২০
        $this->assertSame(7800, $offer->offPerPlate(27800, 2000, 2000, 2));   // 2 plates ৳৩১৮ → ৳২৪০
        $this->assertSame(1000, $offer->offPerPlate(500, 500, 30000));        // never more than food + delivery
    }

    public function test_above_the_limit_holds_the_plate_and_asks(): void
    {
        Queue::fake();
        $this->regular(180);
        $post = $this->postAt(200);

        $order = Order::first();
        $this->assertSame(OrderStatus::Asking, $order->status);
        $this->assertNull($order->delivery_code_hash);
        $this->assertSame(0, $order->delivery_fee_paisa);
        $this->assertTrue($order->ask_until->equalTo(now()->addMinutes(45)));
        $this->assertSame(3, $post->plates_left);
        Queue::assertPushed(SendOrderSms::class, fn ($j) => $j->purpose === OtpPurpose::PriceAsk && $j->code === '');
    }

    public function test_ask_sms_names_price_and_limit(): void
    {
        Log::spy();
        $this->regular(180);
        $this->postAt(200);

        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'প্লেট ৳২২০ (আপনার সীমা ৳১৮০)') && str_contains($m, '৪৫ মিনিটের'));
    }

    public function test_customer_accepts_and_gets_a_delivery_code(): void
    {
        $customer = $this->regular(180);
        $this->postAt(200);
        $order = Order::first();
        Queue::fake();

        $this->actingAs($customer->user, 'sanctum')->getJson('/api/v1/regular')
            ->assertJsonPath('data.today.0.can_accept', true);
        $this->actingAs($customer->user, 'sanctum')->postJson("/api/v1/regular/orders/{$order->id}/accept")
            ->assertOk()->assertJsonPath('data.today.0.status', 'booked');

        $order->refresh();
        $this->assertNotNull($order->delivery_code_hash);
        $this->assertSame(2000, $order->delivery_fee_paisa);
        Queue::assertPushed(SendOrderSms::class, fn ($j) => $j->purpose === OtpPurpose::OrderBooked && strlen($j->code) === 4);

        $this->actingAs($customer->user, 'sanctum')->postJson("/api/v1/regular/orders/{$order->id}/accept")->assertUnprocessable();
    }

    public function test_shahidar_accepts_or_declines_on_the_customers_behalf(): void
    {
        $this->regular(180);
        $this->regular(150);
        $post = $this->postAt(200);
        [$a, $b] = Order::orderBy('id')->get()->all();

        $this->actingAs($this->shahidar, 'sanctum')->getJson('/api/v1/shahidar/today')
            ->assertJsonPath('data.orders.0.status', 'asking')
            ->assertJsonPath('data.orders.0.max_price_paisa', 18000);
        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/orders/{$a->id}/accept")->assertOk()->assertJsonPath('data.status', 'booked');
        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/orders/{$b->id}/skip")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(3, $post->fresh()->plates_left);
    }

    public function test_no_answer_in_time_releases_the_plate(): void
    {
        $this->regular(180);
        $post = $this->postAt(200);

        $this->travel(44)->minutes();
        $this->artisan('orders:expire-asks')->assertSuccessful();
        $this->assertSame(OrderStatus::Asking, Order::first()->status);

        $this->travel(2)->minutes();
        $this->artisan('orders:expire-asks')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, Order::first()->status);
        $this->assertSame('system', Order::first()->cancelled_by);
        $this->assertSame(4, $post->fresh()->plates_left);
    }

    public function test_held_plates_cannot_be_sold_and_cannot_be_picked_up(): void
    {
        $this->regular(180);
        $post = $this->postAt(200, 2);
        $order = Order::first();

        $this->actingAs($this->kitchen->user, 'sanctum')->patchJson("/api/v1/my/posts/{$post->id}", ['plates_left' => 2])->assertUnprocessable();
        $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/orders/{$order->id}/pickup")->assertUnprocessable();
    }

    public function test_cook_sees_the_lowest_limit_and_customer_sets_it(): void
    {
        $customer = $this->regular(180);
        $this->regular(150);
        $this->regular(null);

        $lunch = collect($this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/bookings')->json('data.slots'))->firstWhere('meal_slot', 'lunch');
        // F121: limits are in the customer's price (delivery inside); the cook sees them in hers.
        $this->assertSame(13000, $lunch['price_limit_paisa']);
        $this->assertSame(2, $lunch['limited_customers']);

        $this->actingAs($customer->user, 'sanctum')->putJson('/api/v1/regular', [
            'name' => 'নাসির', 'area_id' => $this->area->id, 'address' => 'বাসা ৭, রোড ২', 'meal_slots' => ['lunch'],
            'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'max_price_taka' => 200,
        ])->assertOk()->assertJsonPath('data.max_price_paisa', 20000)->assertJsonPath('data.booking_summary', 'দুপুর · ১ প্লেট · প্রতিদিন · প্লেট সর্বোচ্চ ৳২০০');
    }

    /** F225 (owner, 19 Dec): price problems go to Customer Experience and top the dashboard, not the area manager. */
    public function test_a_price_hold_goes_to_customer_experience_first(): void
    {
        $role = Role::findOrCreate('Customer Experience', 'web');
        $role->givePermissionTo(Permission::findOrCreate(AdminFeatures::PREFIX.'cx', 'web'));
        $cx = User::factory()->create();
        $cx->assignRole($role);
        $c = $this->regular(180);
        $this->postAt(200);
        $order = Order::first();

        $issue = CxIssue::where('kind', 'price')->firstOrFail();
        $this->assertSame([$c->id, $order->id, 'open'], [$issue->customer_id, $issue->order_id, $issue->status]);
        $this->assertTrue(AppNotification::where('user_id', $cx->id)->where('title', 'like', 'দাম সীমার বেশি%')->exists());
        $this->assertFalse(AppNotification::where('user_id', $this->shahidar->id)->where('title', 'like', 'দাম বেশি%')->exists());

        // the top of the dashboard, with a button to book once the customer says yes
        $this->actingAs($cx);
        Livewire::test(PriceProblems::class)->assertCanSeeTableRecords([$issue])
            ->callTableAction('yes', $issue);
        $this->assertSame(OrderStatus::Booked, $order->fresh()->status);
        $this->assertSame('handled', $issue->fresh()->status);
        $this->assertSame(PriceProblems::class, (new Dashboard)->getWidgets()[0]);
    }

    public function test_no_answer_reopens_it_as_a_meal_that_did_not_go(): void
    {
        $this->regular(180);
        $this->postAt(200);
        $this->travel(46)->minutes();
        app(BookingPlanner::class)->expireAsks();

        $issue = CxIssue::where('kind', 'price')->sole();
        $this->assertSame('open', $issue->status);
        $this->assertStringStartsWith('দামের কারণে খাবার যায়নি', $issue->title);
    }

    /** Owner (1 Jan 2027): a customer who pays Dawat a flat price is never held up by a price. */
    public function test_a_flat_price_customer_is_never_held_up_by_a_price(): void
    {
        $c = $this->regular(150);
        $c->update(['price_mode' => 'flat', 'flat_price_paisa' => 20000]);
        $this->postAt(300);

        $this->assertSame(OrderStatus::Booked, Order::sole()->status);
        $this->assertSame(0, CxIssue::where('kind', 'price')->count());
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(PriceProblems::class)->assertCountTableRecords(0);
    }
}
