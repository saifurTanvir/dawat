<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\DispatchPage;
use App\Filament\Pages\OpsHeadIncomePage;
use App\Models\AppNotification;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Delivery\Dispatch;
use App\Services\Money\OpsHeadPay;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\BookingPlanner;
use App\Support\AdminFeatures;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F184 (owner, 11 Dec): the Operation Head sets each trip's rider and earns a share of its delivery charge. */
class OperationHeadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $head;

    private User $riderA;

    private User $riderB;

    private Area $area;

    private Company $office;

    protected function setUp(): void
    {
        parent::setUp();
        // F259: these tests are about pay per parcel (a monthly salary is the default)
        AppSetting::put(ShahidarPay::KEY, ['type' => 'percent', 'value' => 10000]);
        config(['dawat.orders.sms' => false, 'dawat.rounds.router' => 'straight', 'dawat.rounds.road_factor' => 1.0]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-24 09:00', 'Asia/Dhaka'));
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->admin = User::factory()->admin()->create();
        $this->riderA = User::factory()->create(['name' => 'করিম']);
        $this->riderB = User::factory()->create(['name' => 'রহিম']);
        foreach ([$this->riderA, $this->riderB] as $r) {
            $r->assignRole(Roles::SHAHIDAR);
            $r->shahidarAreas()->attach($this->area);
        }
        $this->head = User::factory()->create(['name' => 'অপারেশন হেড', 'email' => 'ops@dawat.test']);
        $this->head->assignRole(Role::where('name', 'Operation Head')->firstOrFail());
        $this->head = $this->head->fresh();
        $this->office = Company::create(['name' => 'GP House', 'address' => 'বসুন্ধরা', 'area_id' => $this->area->id, 'contact_user_id' => User::factory()->create()->id]);
        $this->office->location = GeoPoint::make(23.8000, 90.4250);
        $this->office->save();
    }

    private function officeBox(int $plates = 2): Order
    {
        $k = Kitchen::factory()->approved()->at(23.8000 + 1000 / 111195, 90.4250)->create(['area_id' => $this->area->id, 'daily_plates' => 20]);
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'company_id' => $this->office->id, 'status' => CustomerStatus::Waiting,
            'meal_slots' => ['lunch'], 'plates' => $plates, 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each']);
        app(PairCustomer::class)($c, $k, $this->riderA, $this->admin);
        $post = Post::factory()->create(['kitchen_id' => $k->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => 10, 'plates_left' => 10, 'price_paisa' => 16000]);
        app(BookingPlanner::class)->bookForPost($post);

        return Order::where('customer_id', $c->id)->sole();
    }

    private function deliver(Order $o, int $deliveryPaisa = 10000): Order
    {
        $o->forceFill(['delivery_fee_paisa' => $deliveryPaisa])->save();
        $o->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()])->save();

        return $o->fresh();
    }

    public function test_the_role_opens_dispatch_and_her_income_but_not_money(): void
    {
        $this->assertTrue($this->head->canUseFeature('dispatch'));
        $this->assertTrue(AdminFeatures::allows(DispatchPage::class, $this->head));
        $this->assertTrue(AdminFeatures::allows(OpsHeadIncomePage::class, $this->head));
        $this->assertFalse($this->head->canUseFeature('money'));

        $this->officeBox();
        $this->actingAs($this->head, 'web');
        $this->get(DispatchPage::getUrl())->assertOk()->assertSee('GP House');
        $this->get(OpsHeadIncomePage::getUrl())->assertOk();
        $this->get('/admin/taka/money')->assertForbidden();
    }

    public function test_she_sets_the_rider_of_an_office_trip_and_it_becomes_hers(): void
    {
        $box = $this->officeBox();
        $trips = app(Dispatch::class)->trips('2026-11-24');
        $this->assertCount(1, $trips);
        $this->assertFalse($trips[0]['confirmed']);
        $this->assertSame($this->riderA->id, $trips[0]['rider_id']);

        $this->actingAs($this->head, 'web');
        Livewire::test(DispatchPage::class)->set('pick.'.$trips[0]['key'], $this->riderB->id)->call('assign', $trips[0]['key']);

        $box->refresh();
        $this->assertSame($this->riderB->id, $box->shahidar_id);
        $this->assertSame($this->head->id, $box->ops_head_id);
        $this->assertTrue(app(Dispatch::class)->trips('2026-11-24')[0]['confirmed']);
    }

    /** F185 (owner, 11 Dec): the delivery man hears it at once; the one who had it hears it moved. */
    public function test_the_rider_is_notified_and_the_old_one_told(): void
    {
        $box = $this->officeBox(3);
        app(Dispatch::class)->assign($this->head, 'office:'.$box->office_drop_id, $this->riderB->id);

        $new = AppNotification::where('user_id', $this->riderB->id)->sole();
        $this->assertStringContainsString('GP House', $new->title);
        $this->assertStringContainsString('৩ প্লেট', $new->body);
        $this->assertSame('/shahidar', $new->url);
        $this->assertStringContainsString('রহিম', AppNotification::where('user_id', $this->riderA->id)->sole()->body);
    }

    public function test_a_rider_from_another_area_is_refused(): void
    {
        $this->officeBox();
        $stranger = User::factory()->create();
        $stranger->assignRole(Roles::SHAHIDAR);
        $this->expectException(ValidationException::class);
        app(Dispatch::class)->assign($this->head, app(Dispatch::class)->trips('2026-11-24')[0]['key'], $stranger->id);
    }

    public function test_default_five_percent_comes_out_of_the_riders_fare(): void
    {
        $box = $this->officeBox();
        app(Dispatch::class)->assign($this->head, 'office:'.$box->office_drop_id, $this->riderA->id);
        $box = $this->deliver($box->fresh(), 10000);

        $this->assertSame(500, $box->ops_head_fee_paisa);     // 5% of ৳100
        $this->assertSame(9500, $box->shahidar_fee_paisa);    // the rider gets 95%
        $this->assertSame(10000, $box->delivery_fee_paisa);   // the customer pays the same
        $this->assertSame(500, app(OpsHeadPay::class)->income($this->head)['due_paisa']);
    }

    public function test_dawat_or_the_customer_can_pay_it_instead(): void
    {
        AppSetting::put(OpsHeadPay::KEY, ['pct_bp' => 500, 'source' => 'dawat']);
        $a = $this->officeBox();
        app(Dispatch::class)->assign($this->head, 'office:'.$a->office_drop_id, $this->riderA->id);
        $a = $this->deliver($a->fresh(), 10000);
        $this->assertSame([500, 10000, 10000], [$a->ops_head_fee_paisa, $a->shahidar_fee_paisa, $a->delivery_fee_paisa]);

        AppSetting::put(OpsHeadPay::KEY, ['pct_bp' => 500, 'source' => 'customer']);
        $this->travelTo(Carbon::parse('2026-11-25 09:00', 'Asia/Dhaka'));
        $b = $this->officeBox();
        app(Dispatch::class)->assign($this->head, 'office:'.$b->office_drop_id, $this->riderA->id);
        $b = $this->deliver($b->fresh(), 10000);
        $this->assertSame([500, 10000, 10500], [$b->ops_head_fee_paisa, $b->shahidar_fee_paisa, $b->delivery_fee_paisa]);
    }

    public function test_nothing_for_trips_she_did_not_set_or_boxes_not_delivered(): void
    {
        $box = $this->deliver($this->officeBox(), 10000); // nobody set the trip
        $this->assertNull($box->ops_head_fee_paisa);
        $this->assertSame(10000, $box->shahidar_fee_paisa);

        $this->travelTo(Carbon::parse('2026-11-25 09:00', 'Asia/Dhaka'));
        $other = $this->officeBox();
        app(Dispatch::class)->assign($this->head, 'office:'.$other->office_drop_id, $this->riderA->id);
        $other->fresh()->forceFill(['status' => OrderStatus::Failed])->save();
        $this->assertSame(0, app(OpsHeadPay::class)->income($this->head)['due_paisa']);
    }

    public function test_admin_pays_her(): void
    {
        $box = $this->officeBox();
        app(Dispatch::class)->assign($this->head, 'office:'.$box->office_drop_id, $this->riderA->id);
        $this->deliver($box->fresh(), 10000);

        app(OpsHeadPay::class)->pay($this->head, $this->admin);
        $income = app(OpsHeadPay::class)->income($this->head);
        $this->assertSame(0, $income['due_paisa']);
        $this->assertSame(500, $income['paid_paisa']);
    }
}
