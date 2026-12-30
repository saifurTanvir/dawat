<?php

namespace Tests\Feature\Shahidar;

use App\Filament\Pages\AreaManagerBoxesPage;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\ShahidarPay;
use App\Services\Shahidars\BoxRounds;
use App\Support\Roles;
use Database\Seeders\TagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** Simple area-manager journey (owner, 3 Dec): today, cash, income, people. */
class SimpleAreaManagerTest extends TestCase
{
    use MenuTheNightBefore;
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Area $area;

    private Kitchen $kitchen;

    private User $admin;

    private User $am;

    protected function setUp(): void
    {
        parent::setUp();
        // F259: these tests are about pay per parcel (a monthly salary is the default)
        AppSetting::put(ShahidarPay::KEY, ['type' => 'percent', 'value' => 10000]);
        AppSetting::put('door_payouts', ['on' => true]); // F186: off by default; these test the door payout itself
        Storage::fake(config('filesystems.media_disk'));
        $this->seed(TagSeeder::class);
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        $this->travelTo(Carbon::parse('2026-11-08 08:30', 'Asia/Dhaka'));
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2000]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id]);
        $this->admin = User::factory()->admin()->create();
        $this->am = User::factory()->create(['name' => 'করিম']);
        $this->am->assignRole(Roles::SHAHIDAR);
        $this->am->shahidarAreas()->attach($this->area);
    }

    private function regular(array $extra = []): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch']] + $extra);
        $this->pairAllowingShared($c, $this->kitchen, $this->am, $this->admin);

        return $c->fresh();
    }

    private function asAm()
    {
        return $this->actingAs($this->am, 'sanctum');
    }

    private function deliveredBox(): Order
    {
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120, 0, [], $this->am);
        $o = Order::latest('id')->firstOrFail();
        $this->asAm()->postJson("/api/v1/shahidar/orders/{$o->id}/pickup")->assertOk();
        $this->asAm()->postJson("/api/v1/shahidar/orders/{$o->id}/deliver", ['cash_received' => true])->assertOk();

        return $o->fresh();
    }

    public function test_he_sends_a_cooks_menu_for_her_only_for_his_own_cooks(): void
    {
        $this->regular();
        // F162: tomorrow's menu, the evening before; posted (as his) next morning.
        $this->asAm()->getJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/day")->assertOk()
            ->assertJsonPath('data.kitchen.id', $this->kitchen->id)
            ->assertJsonPath('data.tomorrow.slots.0.meal_slot', 'lunch');
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/menu", ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ', 'price_taka' => 120])->assertOk()
            ->assertJsonPath('data.tomorrow.slots.0.menu', 'ভাত, মাছ');
        $this->travelTo(now()->addDay()->setTimezone('Asia/Dhaka')->setTime(7, 0));
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame('shahidar', Post::sole()->source);
        $this->assertSame(1, Order::count());

        $other = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->asAm()->getJson("/api/v1/shahidar/kitchens/{$other->id}/day")->assertNotFound();
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$other->id}/menu", ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 100])->assertNotFound();
    }

    public function test_each_delivered_box_earns_him_and_the_admin_pays_him(): void
    {
        $this->regular();
        $o = $this->deliveredBox();
        $this->assertSame(10000, $o->shahidar_fee_paisa); // all of the delivery charge by default (F180: the box's trip, ৳100 at least)

        $this->asAm()->getJson('/api/v1/shahidar/income')->assertOk()
            ->assertJsonPath('data.due_paisa', 10000)
            ->assertJsonPath('data.paid_paisa', 0)
            ->assertJsonPath('data.due_days.0.rows.0.amount_paisa', 10000)
            ->assertJsonPath('data.due_days.0.rows.0.cash_paisa', 22000);

        app(ShahidarPay::class)->pay($this->am, $this->admin, 'বিকাশে');
        $this->asAm()->getJson('/api/v1/shahidar/income')
            ->assertJsonPath('data.due_paisa', 0)
            ->assertJsonPath('data.paid_paisa', 10000)
            ->assertJsonPath('data.payouts.0.note', 'বিকাশে')
            ->assertJsonPath('data.payouts.0.days.0.total_paisa', 10000);

        // A new rule counts for new boxes only.
        AppSetting::put(ShahidarPay::KEY, ['type' => 'fixed', 'value' => 1500]);
        $this->assertSame(10000, $o->fresh()->shahidar_fee_paisa);
    }

    public function test_cash_in_hand_and_what_goes_to_dawat(): void
    {
        $this->regular();
        $this->deliveredBox();
        $this->asAm()->getJson('/api/v1/shahidar/cash')->assertOk()
            ->assertJsonPath('data.held_paisa', 22000)
            ->assertJsonPath('data.collected.0.amount_paisa', 22000)
            ->assertJsonPath('data.cooks_due.0.due_paisa', 10500)
            ->assertJsonPath('data.handovers', []);

        // He pays the cook at her door from it.
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/pay")->assertOk();
        $this->asAm()->getJson('/api/v1/shahidar/cash')->assertJsonPath('data.held_paisa', 11500)
            ->assertJsonPath('data.paid_cooks.0.amount_paisa', 10500);
    }

    public function test_people_shows_tomorrow_and_tastes(): void
    {
        $c = $this->regular(['food_avoid' => 'চিংড়ি']);
        $this->actingAs($c->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();
        $this->asAm()->getJson('/api/v1/shahidar/people')->assertOk()
            ->assertJsonPath('data.customers.0.avoid', 'চিংড়ি')
            ->assertJsonPath('data.customers.0.meals.0.coming', false)
            ->assertJsonPath('data.tomorrow.0.boxes', 0)
            ->assertJsonPath('data.tomorrow.0.off', 1)
            ->assertJsonPath('data.cooks.0.today.0.sent', false);
    }

    public function test_boxes_left_with_a_cook_go_down_as_plates_are_picked_up(): void
    {
        $this->regular();
        $this->asAm()->getJson('/api/v1/shahidar/boxes')->assertOk()
            ->assertJsonPath('data.cooks.0.left', 0)
            ->assertJsonPath('data.cooks.0.low', true)
            ->assertJsonPath('data.low_count', 1);

        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/boxes", ['boxes' => 4])->assertOk()
            ->assertJsonPath('data.cooks.0.left', 4)
            ->assertJsonPath('data.cooks.0.low', false);

        // One box goes out (without a code: on him).
        $o = $this->deliveredBox();
        $this->assertSame('shahidar_tap', $o->confirm_method);
        $this->asAm()->getJson('/api/v1/shahidar/boxes')
            ->assertJsonPath('data.cooks.0.left', 3)
            ->assertJsonPath('data.cooks.0.used', 1);

        // A wrong entry goes within 10 minutes; not after.
        $id = $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/boxes", ['boxes' => 40])->json('data.cooks.0.history.0.id');
        $this->asAm()->deleteJson("/api/v1/shahidar/boxes/{$id}")->assertOk()->assertJsonPath('data.cooks.0.left', 3);
        $this->travel(11)->minutes();
        $first = $this->asAm()->getJson('/api/v1/shahidar/boxes')->json('data.cooks.0.history.0.id');
        $this->asAm()->deleteJson("/api/v1/shahidar/boxes/{$first}")->assertUnprocessable();

        $other = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$other->id}/boxes", ['boxes' => 4])->assertNotFound();
    }

    public function test_box_round_plans_the_total_and_records_each_house(): void
    {
        $this->regular();
        $second = Kitchen::factory()->approved()->at(23.8100, 90.3700)->create(['area_id' => $this->area->id]);
        $c2 = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch']]);
        $this->pairAllowingShared($c2, $second, $this->am, $this->admin);
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/boxes", ['boxes' => 4])->assertOk();
        BoxRounds::giveToAreaManager($this->am, $this->admin, 50, null);

        // 10 each: the first has 4 (needs 6), the second none (needs 10).
        $this->asAm()->getJson('/api/v1/shahidar/box-round/plan?per_cook=10')->assertOk()
            ->assertJsonPath('data.total', 16)
            ->assertJsonPath('data.in_hand', 46)
            ->assertJsonCount(2, 'data.cooks');

        $r = $this->asAm()->postJson('/api/v1/shahidar/box-round', ['per_cook' => 10, 'lat' => 23.80, 'lng' => 90.36])->assertOk()
            ->assertJsonPath('data.total', 16)->assertJsonCount(2, 'data.stops')->json('data');
        $this->assertNotNull($r['back_url']);
        $this->asAm()->getJson('/api/v1/shahidar/box-round/plan?per_cook=10')->assertJsonPath('data.current_id', $r['id']);

        [$a, $b] = $r['stops'];
        $this->asAm()->postJson("/api/v1/shahidar/box-round/stops/{$a['id']}/give", ['boxes' => $a['boxes']])->assertOk()
            ->assertJsonPath('data.next_id', $b['id']);
        $this->asAm()->postJson("/api/v1/shahidar/box-round/stops/{$b['id']}/skip")->assertOk()
            ->assertJsonPath('data.finished', true);
        $cooks = collect($this->asAm()->getJson('/api/v1/shahidar/boxes')->json('data.cooks'))->keyBy('id');
        $this->assertSame(10, $cooks[$this->kitchen->id]['left']);
        $this->assertSame(0, $cooks[$second->id]['left']);

        // Not his round: not his to touch.
        $other = User::factory()->create();
        $other->assignRole(Roles::SHAHIDAR);
        $this->actingAs($other, 'sanctum')->getJson("/api/v1/shahidar/box-rounds/{$r['id']}")->assertNotFound();
    }

    /** F207 (owner, 18 Dec): the box round's first visit to a cook with no map takes it. */
    public function test_box_round_takes_the_cooks_map_on_the_first_visit(): void
    {
        config(['dawat.first_visit_pin' => true]);
        $this->regular();
        BoxRounds::giveToAreaManager($this->am, $this->admin, 50, null);
        $r = $this->asAm()->postJson('/api/v1/shahidar/box-round', ['per_cook' => 10])->assertOk()->json('data');
        $stop = $r['stops'][0];
        $this->kitchen->forceFill(['location' => null])->save();

        $this->asAm()->postJson("/api/v1/shahidar/box-round/stops/{$stop['id']}/give", ['boxes' => 5])
            ->assertStatus(422)->assertJsonPath('pin_needed.for', 'kitchen');
        $this->asAm()->postJson("/api/v1/shahidar/box-round/stops/{$stop['id']}/give", ['boxes' => 5, 'pin_lat' => 23.801, 'pin_lng' => 90.361, 'pin_accuracy' => 15])
            ->assertOk();
        $this->assertEqualsWithDelta(23.801, $this->kitchen->fresh()->location->lat, 0.000001);
        $this->assertSame($this->am->id, $this->kitchen->fresh()->location_set_by);
    }

    public function test_admin_enters_boxes_for_an_area_manager_and_sees_use_by_month(): void
    {
        $this->regular();
        $this->actingAs($this->admin);
        Livewire::test(AreaManagerBoxesPage::class)
            ->callAction('giveBoxes', ['boxes' => 100, 'note' => 'প্রথম চালান'], ['shahidar' => $this->am->id])
            ->assertHasNoActionErrors();
        $this->deliveredBox();

        $row = BoxRounds::ledger()->firstWhere('shahidar.id', $this->am->id);
        $this->assertSame(100, $row['given']);
        $this->assertSame(1, $row['used']);
        $this->assertSame(99, $row['left']);
        $this->assertSame('নভেম্বর ২০২৬', $row['months'][0]['label']);
        $this->actingAs($this->admin);
        Livewire::test(AreaManagerBoxesPage::class)->assertSee('প্রথম চালান')->assertSee('৯৯টা');
    }
}
