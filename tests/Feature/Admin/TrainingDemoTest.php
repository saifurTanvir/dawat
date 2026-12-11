<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\DispatchPage;
use App\Filament\Resources\CallRequests\CallRequestResource;
use App\Models\AppNotification;
use App\Models\CallRequest;
use App\Models\Company;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenServeDay;
use App\Models\MealChoice;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\Delivery\Dispatch;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;
use App\Services\Training\TrainingDemo;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** F185 (owner, 11 Dec): training sets for the Operation Head, Customer Experience and delivery men. */
class TrainingDemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.orders.sms' => false, 'dawat.rounds.router' => 'straight', 'dawat.rounds.road_factor' => 1.0]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-12 09:00', 'Asia/Dhaka'));
        $this->seed(DatabaseSeeder::class);
    }

    public function test_ops_has_five_offices_of_ten_and_every_kind_of_trip(): void
    {
        $this->artisan('demo:training', ['scenario' => 'ops', '--keep' => true])->assertSuccessful();

        $this->assertSame(5, Company::count());
        foreach (Company::all() as $office) {
            $this->assertSame(10, Customer::where('company_id', $office->id)->count());
        }
        // Office 1 takes 12 plates, so it goes in two trips; the other four in one.
        $this->assertSame(6, OfficeDrop::whereDate('service_date', BookingPlanner::today())->count());
        $this->assertSame(4, Customer::whereNull('company_id')->count());
        $trips = app(Dispatch::class)->trips(BookingPlanner::today());
        $this->assertGreaterThanOrEqual(10, count($trips));
        $this->assertFalse(collect($trips)->contains('confirmed', true)); // the trainee sets them

        // Numbers as the owner set them.
        $this->assertTrue(User::where('phone', '01300000001')->first()->isAdmin());
        $this->assertTrue(User::where('phone', '01600000001')->first()->canUseFeature('dispatch'));
        $this->assertTrue(User::where('phone', '01400000001')->first()->isShahidar());
        $this->assertNotNull(Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000001'))->first());
        $this->assertSame(1, Kitchen::where('status', 'pending')->count());
        $this->assertTrue(Order::where('status', OrderStatus::Asking)->exists()); // over a price limit
        $this->assertSame(1, KitchenServeDay::where('serving', false)->count());
        // Most cooks one meal; the two home cooks give lunch and dinner.
        $this->assertSame(2, Order::where('meal_slot', 'dinner')->distinct()->count('kitchen_id'));

        // The trainee's pages open with the data on them.
        $this->actingAs(User::where('phone', '01600000002')->first(), 'web');
        $this->get(DispatchPage::getUrl())->assertOk()->assertSee('মেঘনা লজিস্টিকস');
        $this->get('/admin')->assertOk();
    }

    public function test_cx_has_people_to_call_and_people_saying_no(): void
    {
        $this->artisan('demo:training', ['scenario' => 'cx', '--keep' => true])->assertSuccessful();

        $this->assertGreaterThanOrEqual(6, CallRequest::where('reason', 'like', 'নতুন গ্রাহক%')->count());
        $this->assertTrue(CallRequest::where('reason', 'like', 'গ্রাহক — আর খাবার%')->exists());
        $this->assertTrue(CallRequest::where('reason', 'like', 'গৃহিণী — কাল খাবার%')->exists());
        $this->assertTrue(MealChoice::where('choice', 'skip')->exists());
        $this->assertSame(3, Remark::whereDate('follow_up_on', BookingPlanner::today())->count());
        $this->assertSame(1, Customer::where('status', 'waiting')->count());
        $this->assertTrue(User::where('phone', '01500000001')->first()->isStaff());

        $this->actingAs(User::where('phone', '01500000002')->first(), 'web');
        $this->get(CallRequestResource::getUrl())->assertOk()->assertSee('গ্রাহক — আর খাবার')->assertSee('নতুন গ্রাহক — মেরুল')->assertDontSee('গুলশান ১');
        $this->get('/admin')->assertOk();
    }

    public function test_delivery_men_get_three_trips_each_with_a_notification(): void
    {
        $this->artisan('demo:training', ['scenario' => 'delivery', '--keep' => true])->assertSuccessful();

        foreach (['01400000001', '01400000002'] as $phone) {
            $rider = User::where('phone', $phone)->first();
            $trips = collect(app(Dispatch::class)->trips(BookingPlanner::today()))->where('rider_id', $rider->id);
            $this->assertCount(3, $trips);
            $this->assertTrue($trips->every(fn ($t) => $t['confirmed']));
            $this->assertSame(3, AppNotification::where('user_id', $rider->id)->where('title', 'like', '🛵 আপনার ট্রিপ%')->count());
        }
        $this->assertSame(0, Order::whereDate('service_date', BookingPlanner::today())->whereNull('ready_at')->count());
        $this->assertSame(0, OfficeDrop::whereNull('code')->count());

        // The trainee finishes his three trips in the app: start, pick up at each cook, give at the office.
        $rider = User::where('phone', '01400000002')->first();
        $this->actingAs($rider);
        $this->getJson('/api/v1/shahidar/today')->assertOk();
        foreach (OfficeDrop::whereHas('orders', fn ($q) => $q->where('shahidar_id', $rider->id))->get() as $drop) {
            $this->postJson("/api/v1/shahidar/drops/{$drop->id}/round/start", ['lat' => 23.786, 'lng' => 90.425])->assertOk();
            foreach ($drop->orders()->distinct()->pluck('kitchen_id') as $kitchenId) {
                $this->postJson("/api/v1/shahidar/drops/{$drop->id}/pickup", ['kitchen_id' => $kitchenId])->assertOk();
            }
            $this->postJson("/api/v1/shahidar/drops/{$drop->id}/deliver", ['code' => $drop->code])->assertOk();
        }
        $home = Order::where('shahidar_id', $rider->id)->whereNull('office_drop_id')->sole();
        $this->postJson("/api/v1/shahidar/orders/{$home->id}/pickup")->assertOk();
        $this->postJson("/api/v1/shahidar/orders/{$home->id}/deliver", ['code' => $home->fresh()->delivery_code])->assertOk();
        $this->assertSame(9, Order::where('shahidar_id', $rider->id)->where('status', OrderStatus::Delivered)->count());
    }

    /** F187: the owner's one-day video — the evening before, the night, the morning. */
    public function test_journey_runs_from_the_evening_to_booked_trips(): void
    {
        $this->artisan('demo:training', ['scenario' => 'journey', '--keep' => true])->assertSuccessful();
        $this->assertSame(0, AppNotification::count());
        $this->assertSame(0, Order::whereDate('service_date', BookingPlanner::today())->where('status', '!=', OrderStatus::Delivered)->count());
        $tomorrow = CookDay::now()->addDay()->toDateString();
        CookMenu::create(['kitchen_id' => Kitchen::orderBy('id')->value('id'), 'date' => $tomorrow, 'meal_slot' => 'lunch', 'title' => 'ভাত, ডাল', 'price_paisa' => 15000]);

        $this->artisan('demo:training', ['scenario' => 'journey', '--night' => true])->assertSuccessful();
        $this->assertTrue(AppNotification::where('title', 'like', 'কাল দুপুর%')->exists());

        $this->artisan('demo:training', ['scenario' => 'journey', '--morning' => true])->assertSuccessful();
        $today = Order::whereDate('service_date', BookingPlanner::today())->get();
        $this->assertGreaterThanOrEqual(17, $today->where('status', OrderStatus::Booked)->count());
        $this->assertSame(3, OfficeDrop::whereDate('service_date', BookingPlanner::today())->count()); // A: 1 trip, B: 2
        $this->assertSame(0, OfficeDrop::whereDate('service_date', BookingPlanner::today())->whereHas('company', fn ($q) => $q->where('receive_mode', 'team_discount'))->whereNull('receiver_customer_id')->count());
    }

    public function test_never_on_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        app(TrainingDemo::class)->build('ops');
    }

    public function test_the_team_logs_in_with_a_phone_number(): void
    {
        $this->artisan('demo:training', ['scenario' => 'cx', '--keep' => true])->assertSuccessful();
        Livewire::test(Login::class)->set('data.email', '01500000001')->set('data.password', TrainingDemo::PASSWORD)->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs(User::where('phone', '01500000001')->first());
    }
}
