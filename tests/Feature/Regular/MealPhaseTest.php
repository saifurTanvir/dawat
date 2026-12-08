<?php

namespace Tests\Feature\Regular;

use App\Enums\OrderStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F171 (owner, 8 Dec): the meal at hand stays open; a meal whose every box is cleared folds, tomorrow comes up. */
class MealPhaseTest extends TestCase
{
    use MenuTheNightBefore;
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    public function test_each_app_folds_a_meal_once_every_box_is_cleared(): void
    {
        Storage::fake(config('filesystems.media_disk'));
        $this->travelTo(Carbon::parse('2026-11-09 07:30', 'Asia/Dhaka'));
        $area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $admin = User::factory()->admin()->create();
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $c = Customer::factory()->create(['area_id' => $area->id, 'meal_slots' => ['lunch', 'dinner'], 'plates' => 1, 'billing' => 'monthly']);
        $this->pairAllowingShared($c, $kitchen, $am, $admin);
        $this->menuToday($kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->menuToday($kitchen, 'dinner', 'রুটি', 100);
        $lunch = Order::where('meal_slot', 'lunch')->sole();

        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertOk()
            ->assertJsonPath('data.focus', 'lunch')->assertJsonPath('data.meals.lunch.done', false);
        $this->actingAs($kitchen->user, 'sanctum')->getJson('/api/v1/my/day')->assertJsonPath('data.meals.lunch.done', false);

        // Picked up: the cook's part of lunch is over; the area manager's is not.
        $lunch->forceFill(['status' => OrderStatus::PickedUp, 'picked_at' => now()])->save();
        $this->actingAs($kitchen->user, 'sanctum')->getJson('/api/v1/my/day')
            ->assertJsonPath('data.meals.lunch.done', true)->assertJsonPath('data.meals.lunch.summary', '✅ দুপুর শেষ · ১/১ বক্স নিয়ে গেছেন')
            ->assertJsonPath('data.focus', 'dinner');
        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertJsonPath('data.focus', 'lunch');

        // Delivered (billed monthly, so no cash to take): lunch folds for him and for the customer.
        $lunch->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()])->save();
        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')
            ->assertJsonPath('data.meals.lunch.done', true)->assertJsonPath('data.focus', 'dinner');
        $today = $this->actingAs($c->user, 'sanctum')->getJson('/api/v1/my/meals')->json('data.today');
        $this->assertSame([true, false], array_column($today, 'done'));

        // Dinner cleared too: tomorrow is at hand. No clock folds a meal by itself.
        Order::where('meal_slot', 'dinner')->update(['status' => OrderStatus::Failed]);
        $this->travelTo(Carbon::parse('2026-11-09 23:30', 'Asia/Dhaka'));
        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertJsonPath('data.focus', 'tomorrow')
            ->assertJsonPath('data.meals.dinner.summary', '✅ রাত শেষ · ০/১ বক্স পৌঁছেছে · ১টা পৌঁছানো যায়নি');
    }

    public function test_from_3pm_the_area_manager_sees_cooks_who_have_not_sent_tomorrows_dish(): void
    {
        $this->travelTo(Carbon::parse('2026-11-08 14:00', 'Asia/Dhaka'));
        $area = Area::factory()->create();
        $kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $c = Customer::factory()->create(['area_id' => $area->id, 'meal_slots' => ['lunch'], 'plates' => 1]);
        $this->pairAllowingShared($c, $kitchen, $am, User::factory()->admin()->create());

        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertJsonPath('data.waiting', []);
        $this->travelTo(Carbon::parse('2026-11-08 15:00', 'Asia/Dhaka'));
        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertJsonCount(1, 'data.waiting')
            ->assertJsonPath('data.waiting.0.kitchen_id', $kitchen->id);
        $this->actingAs($kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120])->assertOk();
        $this->actingAs($am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertJsonPath('data.waiting', []);
    }
}
