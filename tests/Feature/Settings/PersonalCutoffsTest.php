<?php

namespace Tests\Feature\Settings;

use App\Enums\MealSlot;
use App\Filament\Actions\PersonalCutoffsAction;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Settings\Cutoffs;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F177 (owner, 9 Dec): the admin sets times for one cook or customer; the rest follow everyone's. */
class PersonalCutoffsTest extends TestCase
{
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    private Area $area;

    private User $shahidar;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-09 20:00');
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id, 'daily_plates' => 3]);
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create();
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Dhaka'));
    }

    private function regular(array $extra = []): Customer
    {
        $c = Customer::factory()->create($extra + ['area_id' => $this->area->id, 'meal_slots' => ['lunch'], 'plates' => 1]);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, $this->admin);

        return $c->fresh();
    }

    public function test_a_cooks_own_menu_time_is_honoured_and_others_keep_everyones(): void
    {
        $this->regular();
        $other = Kitchen::factory()->approved()->at(23.81, 90.36)->create(['area_id' => $this->area->id]);
        $this->assertSame([], Cutoffs::savePerson($this->kitchen, ['menu_until' => '21:45', 'menu_reminder' => '21:15']));
        $this->assertSame('21:45', Cutoffs::time('menu_until', $this->kitchen->fresh()));
        $this->assertSame('21:00', Cutoffs::time('menu_until', $other));

        // 9:30pm: everyone's time has passed, hers has not.
        $this->at('2026-11-09 21:30');
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'বিরিয়ানি', 'price_taka' => 150])->assertOk();

        // The 9pm close leaves her alone; her own 9:45 closes her and tells her customers.
        $this->at('2026-11-09 21:00');
        $this->assertTrue(Cutoffs::isNowForAnyone('menu_until'));
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertNull(CookMenu::sole()->customers_told_at);
        $this->at('2026-11-09 21:45');
        $this->assertTrue(Cutoffs::isNowForAnyone('menu_until'));
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertNotNull(CookMenu::sole()->customers_told_at);
        $this->at('2026-11-09 21:50');
        $this->assertFalse(Cutoffs::isNowForAnyone('menu_until'));
    }

    public function test_a_customers_own_answer_time(): void
    {
        $late = $this->regular();
        $usual = $this->regular();
        Cutoffs::savePerson($late, ['customer_tomorrow_until' => '23:30']);
        $this->at('2026-11-09 22:30');
        $this->actingAs($usual->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertUnprocessable();
        $this->actingAs($late->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();
    }

    public function test_bad_personal_times_are_refused_and_empty_means_everyones(): void
    {
        // Her menu after the customers' answer time: customers would not see it first.
        $this->assertNotEmpty(Cutoffs::savePerson($this->kitchen, ['menu_until' => '23:00']));
        $this->assertNull($this->kitchen->fresh()->cutoffs);
        // A customer key on a cook is ignored.
        Cutoffs::savePerson($this->kitchen, ['ready_lunch_to' => '15:00', 'customer_days_ahead' => 3]);
        $this->assertSame(['ready_lunch_to' => '15:00'], $this->kitchen->fresh()->cutoffs);
        $this->assertSame(['10:00', '15:00'], Cutoffs::ready(MealSlot::Lunch->value, $this->kitchen->fresh()));
        Cutoffs::savePerson($this->kitchen, ['ready_lunch_to' => '']);
        $this->assertNull($this->kitchen->fresh()->cutoffs);
    }

    public function test_only_the_admin_sees_the_action(): void
    {
        $c = $this->regular();
        $this->actingAs($this->admin);
        Livewire::test(ViewKitchen::class, ['record' => $this->kitchen->getRouteKey()])
            ->callAction('personalCutoffs', ['menu_until' => '21:30'])->assertHasNoActionErrors();
        $this->assertSame(['menu_until' => '21:30'], $this->kitchen->fresh()->cutoffs);
        Livewire::test(ViewCustomer::class, ['record' => $c->getRouteKey()])
            ->callAction('personalCutoffs', ['customer_days_ahead' => 30])->assertHasNoActionErrors();
        $this->assertSame(['customer_days_ahead' => 30], $c->fresh()->cutoffs);

        $staff = User::factory()->create();
        $staff->assignRole(Roles::SHAHIDAR);
        $this->actingAs($staff);
        $this->assertFalse(PersonalCutoffsAction::make()->record($c)->isVisible());
    }
}
