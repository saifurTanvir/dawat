<?php

namespace Tests\Feature\Admin;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\PairingsPage;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\User;
use App\Services\Regular\MealSwitch;
use App\Support\Roles;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** Owner (20 Dec): each meal of a pair switched on or off for today or tomorrow from the জুটি page. */
class MealSwitchTest extends TestCase
{
    use MenuTheNightBefore;
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    private User $admin;

    private User $am;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
        $this->travelTo(Carbon::parse('2026-11-09 07:00', 'Asia/Dhaka'));
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id, 'daily_plates' => 3]);
        $this->admin = User::factory()->admin()->create();
        $this->am = User::factory()->create();
        $this->am->assignRole(Roles::SHAHIDAR);
        $this->am->shahidarAreas()->attach($this->area);
    }

    private function regular(array $slots = ['lunch']): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => $slots, 'plates' => 1]);
        $this->pairAllowingShared($c, $this->kitchen, $this->am, $this->admin);

        return $c->fresh();
    }

    public function test_switching_todays_booked_meal_off_and_on_again(): void
    {
        $c = $this->regular();
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->travelTo(Carbon::parse('2026-11-09 11:00', 'Asia/Dhaka'));
        $this->assertSame('on', MealSwitch::state($c, 'today', MealSlot::Lunch)['tone']);
        $this->assertFalse(MealSwitch::state($c, 'today', MealSlot::Dinner)['on']); // not in the booking

        $sw = app(MealSwitch::class);
        $this->assertTrue($sw->set($c, 'today', MealSlot::Lunch, false, $this->admin, 'অফিসে খাওয়া আছে'));
        $this->assertSame(OrderStatus::Cancelled, Order::where('customer_id', $c->id)->sole()->status);
        $this->assertSame('cancel', MealSwitch::state($c, 'today', MealSlot::Lunch)['tone']);
        $this->assertFalse($sw->set($c, 'today', MealSlot::Lunch, false, $this->admin, 'আবার')); // already off: nothing

        $this->assertTrue($sw->set($c, 'today', MealSlot::Lunch, true, $this->admin, 'আবার খাবেন'));
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->latest('id')->first()->status);
    }

    public function test_tomorrow_off_and_an_extra_meal_on(): void
    {
        $c = $this->regular();
        $sw = app(MealSwitch::class);
        $sw->set($c, 'tomorrow', MealSlot::Lunch, false, $this->admin, 'বাড়িতে নেই');
        $sw->set($c, 'tomorrow', MealSlot::Dinner, true, $this->admin, 'মেহমান আসবেন');
        $this->assertSame('skip', MealChoice::where('customer_id', $c->id)->where('meal_slot', 'lunch')->sole()->choice);
        $this->assertSame('extra', MealChoice::where('customer_id', $c->id)->where('meal_slot', 'dinner')->sole()->choice);
        $this->assertFalse(MealSwitch::state($c, 'tomorrow', MealSlot::Lunch)['on']);
        $this->assertTrue(MealSwitch::state($c, 'tomorrow', MealSlot::Dinner)['on']);
    }

    public function test_the_page_shows_the_chips_and_switches_one_pair_and_many(): void
    {
        [$a, $b] = [$this->regular(), $this->regular()];
        $this->actingAs($this->admin);

        Livewire::test(PairingsPage::class)->assertSee('আজ / কাল')
            ->callAction(TestAction::make('meals')->table($a), ['tomorrow_lunch' => false, 'today_lunch' => true, 'today_dinner' => false, 'tomorrow_dinner' => false, 'reason' => 'বেড়াতে যাবেন'])
            ->assertHasNoFormErrors()->assertNotified();
        $this->assertFalse(MealSwitch::state($a->fresh(), 'tomorrow', MealSlot::Lunch)['on']);
        $this->assertTrue(MealSwitch::state($a->fresh(), 'today', MealSlot::Lunch)['on']); // unchanged

        Livewire::test(PairingsPage::class)->assertTableBulkActionVisible('bulkMeals')
            ->callTableBulkAction('bulkMeals', [$a, $b], ['day' => 'tomorrow', 'slot' => 'dinner', 'on' => 'on', 'reason' => 'অফিসে পার্টি'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertTrue(MealSwitch::state($b->fresh(), 'tomorrow', MealSlot::Dinner)['on']);
        $this->assertTrue(MealSwitch::state($a->fresh(), 'tomorrow', MealSlot::Dinner)['on']);
    }
}
