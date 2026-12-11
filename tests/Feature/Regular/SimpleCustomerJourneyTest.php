<?php

namespace Tests\Feature\Regular;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Orders\BookingPlanner;
use App\Support\Roles;
use Database\Seeders\TagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** Simple customer journey (owner, 3 Dec): home, money, paid, settings. */
class SimpleCustomerJourneyTest extends TestCase
{
    use MenuTheNightBefore;
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Area $area;

    private Kitchen $kitchen;

    private User $admin;

    private User $shahidar;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
        $this->seed(TagSeeder::class);
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        // Sunday 8 Nov 2026 in Dhaka.
        $this->at('2026-11-08 08:30');
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2000]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id]);
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create(['name' => 'করিম']);
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Dhaka'));
    }

    private function regular(array $slots = ['lunch', 'dinner'], array $extra = []): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => $slots] + $extra);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, $this->admin);

        return $c->fresh();
    }

    private function as(Customer $c)
    {
        return $this->actingAs($c->user, 'sanctum');
    }

    private function cookSends(string $slot = 'lunch', int $taka = 120): void
    {
        $this->menuToday($this->kitchen, $slot, 'ভাত, মাছ', $taka);
    }

    private function expected(string $slot, string $date): int
    {
        return app(BookingPlanner::class)->expected($this->kitchen, MealSlot::from($slot), $date)->count();
    }

    public function test_not_a_regular_customer_gets_404_so_the_app_shows_the_sign_up(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/my/meals')->assertNotFound();
    }

    public function test_tomorrow_each_meal_can_be_turned_off_and_back_until_10pm(): void
    {
        $c = $this->regular();
        $this->as($c)->getJson('/api/v1/my/meals')->assertOk()
            ->assertJsonPath('data.tomorrow.label', 'কাল সোমবার, ৯ নভে')
            ->assertJsonPath('data.tomorrow.meals.0.taking', true)
            ->assertJsonPath('data.tomorrow.meals.1.taking', true);

        $this->at('2026-11-08 21:50');
        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => false])->assertOk()
            ->assertJsonPath('data.tomorrow.meals.1.taking', false)
            ->assertJsonPath('data.tomorrow.meals.0.taking', true);
        $this->assertSame(1, $this->expected('lunch', '2026-11-09'));
        $this->assertSame(0, $this->expected('dinner', '2026-11-09'));

        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => true])->assertOk();
        $this->assertSame(1, $this->expected('dinner', '2026-11-09'));

        // After midnight "tomorrow" is the next day: today can no longer be changed.
        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => false])->assertOk();
        // F162 (owner, 7 Dec): 10pm is the end.
        $this->at('2026-11-08 22:00');
        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => true])->assertUnprocessable();
        $this->at('2026-11-09 00:30');
        $this->as($c)->getJson('/api/v1/my/meals')->assertJsonPath('data.tomorrow.date', '2026-11-10')
            ->assertJsonPath('data.tomorrow.meals.1.taking', true);
        $this->assertSame(0, $this->expected('dinner', '2026-11-09'));
    }

    public function test_days_of_the_week_change_from_tomorrow_and_notes_reach_the_cook_without_names(): void
    {
        $c = $this->regular(['lunch']);
        // Sunday: drop Sunday and Monday. Today still counts; Monday is off.
        $this->as($c)->putJson('/api/v1/my/meals/settings', ['weekdays' => [2, 3, 4, 5, 6], 'food_avoid' => 'গরুর মাংস', 'food_prefs' => 'ঝাল কম'])->assertOk()
            ->assertJsonPath('data.weekdays', [2, 3, 4, 5, 6])
            ->assertJsonPath('data.days.0.weekday', 1);
        $this->assertSame(1, $this->expected('lunch', '2026-11-08'));
        $this->assertSame(0, $this->expected('lunch', '2026-11-09'));
        $this->as($c)->getJson('/api/v1/my/meals')->assertJsonPath('data.tomorrow.not_a_day', true);

        $tastes = $this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/day')->json('data.today.slots.0.tastes');
        $this->assertSame([['avoid' => 'গরুর মাংস', 'prefs' => 'ঝাল কম']], $tastes);
        $this->assertStringNotContainsString($c->user->name, json_encode($tastes, JSON_UNESCAPED_UNICODE));

        // After midnight the new days become the days.
        $this->at('2026-11-09 00:01');
        $this->artisan('cook-days apply')->assertSuccessful();
        $c->refresh();
        $this->assertSame([2, 3, 4, 5, 6], $c->weekdays);
        $this->assertNull($c->weekdays_next_from);

        // None picked: no food, and the home page says so.
        $this->as($c)->putJson('/api/v1/my/meals/settings', ['weekdays' => []])->assertOk();
        $this->as($c)->getJson('/api/v1/my/meals')->assertJsonPath('data.needs_days', true);
    }

    public function test_a_whole_day_off_from_tomorrow_and_back_on_inside_a_longer_break(): void
    {
        $c = $this->regular();
        $this->as($c)->putJson('/api/v1/my/meals/days/2026-11-08', ['off' => true])->assertUnprocessable();
        $this->as($c)->putJson('/api/v1/my/meals/days/2026-11-10', ['off' => true])->assertOk()
            ->assertJsonPath('data.days.1.off', true);
        $this->assertSame(0, $this->expected('lunch', '2026-11-10'));
        $this->assertSame(0, $this->expected('dinner', '2026-11-10'));
        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();

        // A five-day break set elsewhere; one day in the middle back on.
        CustomerPause::where('customer_id', $c->id)->delete();
        app(BookingPlanner::class)->pause($c, '2026-11-10', '2026-11-14');
        $this->as($c)->putJson('/api/v1/my/meals/days/2026-11-12', ['off' => false])->assertOk();
        $this->assertSame(1, $this->expected('lunch', '2026-11-12'));
        $this->assertSame(0, $this->expected('lunch', '2026-11-11'));
        $this->assertSame(0, $this->expected('lunch', '2026-11-13'));
        $this->assertSame(2, CustomerPause::where('customer_id', $c->id)->count());
    }

    public function test_paid_opens_only_after_the_area_manager_wrote_the_money_came(): void
    {
        $c = $this->regular(['lunch', 'dinner']);
        $this->cookSends('lunch', 120);
        $this->cookSends('dinner', 100);
        $lunch = Order::where('customer_id', $c->id)->where('meal_slot', 'lunch')->sole();
        $dinner = Order::where('customer_id', $c->id)->where('meal_slot', 'dinner')->sole();
        Order::whereKey([$lunch->id, $dinner->id])->update(['status' => OrderStatus::Delivered]);

        $due = $this->as($c)->getJson('/api/v1/my/meals/money')->assertOk()->json('data.due');
        $this->assertSame(12000 + 10000 + 10000 + 10000, $due['total_paisa']); // F180: each home box's own trip, ৳100 at least
        $this->assertFalse($due['rows'][0]['can_confirm']);
        $this->as($c)->postJson("/api/v1/my/meals/money/{$lunch->id}/paid")->assertUnprocessable();

        // The area manager took the cash for lunch.
        $lunch->forceFill(['paid_at' => now(), 'collected_by' => $this->shahidar->id, 'payment_method' => 'cash'])->save();
        $this->as($c)->postJson("/api/v1/my/meals/money/{$lunch->id}/paid")->assertOk()
            ->assertJsonPath('data.due.total_paisa', 20000)
            ->assertJsonPath('data.paid.total_paisa', 22000)
            ->assertJsonPath('data.paid.months.0.label', 'নভেম্বর ২০২৬')
            ->assertJsonPath('data.paid.months.0.rows.0.can_undo', true);

        // Undo within 10 minutes.
        $this->as($c)->postJson("/api/v1/my/meals/money/{$lunch->id}/undo")->assertOk()->assertJsonPath('data.due.total_paisa', 42000);

        // Then dinner too, and both at once.
        $dinner->forceFill(['paid_at' => now(), 'collected_by' => $this->shahidar->id, 'payment_method' => 'cash'])->save();
        $this->as($c)->getJson('/api/v1/my/meals/money')->assertJsonPath('data.due.ready', 2);
        $this->as($c)->postJson('/api/v1/my/meals/money/paid-all')->assertOk()
            ->assertJsonPath('data.due.total_paisa', 0)
            ->assertJsonPath('data.paid.total_paisa', 42000);

        $this->travel(11)->minutes();
        $this->as($c)->postJson("/api/v1/my/meals/money/{$lunch->id}/undo")->assertUnprocessable();

        // Someone else's box: not theirs to touch.
        $other = $this->regular(['lunch']);
        $this->as($other)->postJson("/api/v1/my/meals/money/{$lunch->id}/undo")->assertNotFound();
    }

    public function test_midnight_tells_the_cook_and_area_manager_who_is_not_eating_today(): void
    {
        $c = $this->regular(['lunch']);
        $this->at('2026-11-08 21:30');
        $this->as($c)->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();
        $this->at('2026-11-09 00:01');
        $this->artisan('cook-days apply')->assertSuccessful()->expectsOutputToContain('done: 1');

        // And the cook's page counts only who is eating.
        $this->at('2026-11-09 08:00');
        $this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/day')->assertJsonPath('data.today.slots', []);
    }
}
