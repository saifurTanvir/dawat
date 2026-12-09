<?php

namespace Tests\Feature\Kitchen;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenAction;
use App\Models\Order;
use App\Models\Post;
use App\Models\Remark;
use App\Models\User;
use App\Services\Exceptions\DayOverride;
use App\Services\Kitchens\CookDay;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F176 (owner, 9 Dec): admin and area manager change a cook's or a customer's today/tomorrow outside the times. */
class DayOverrideTest extends TestCase
{
    use MenuTheNightBefore;
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    private Area $area;

    private User $shahidar;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
        $this->at('2026-11-09 11:00');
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

    private function asAm()
    {
        return $this->actingAs($this->shahidar, 'sanctum');
    }

    public function test_the_area_manager_changes_todays_price_after_booking_and_the_boxes_take_it(): void
    {
        $c = $this->regular();
        $this->at('2026-11-09 07:00');
        $post = $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->at('2026-11-09 11:00');

        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => true, 'title' => 'খিচুড়ি', 'price_taka' => 100])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => true, 'title' => 'খিচুড়ি', 'price_taka' => 100, 'reason' => 'মাছ পাওয়া যায়নি'])
            ->assertOk();

        $order = Order::where('customer_id', $c->id)->sole();
        $this->assertSame(['খিচুড়ি', 10000], [$order->title, $order->food_paisa]);
        $this->assertSame(10000, $post->fresh()->price_paisa);
        $this->assertTrue(KitchenAction::where('kitchen_id', $this->kitchen->id)->where('action', 'override')->where('details', 'like', '%মাছ পাওয়া যায়নি%')->exists());
    }

    public function test_another_area_managers_cook_is_not_his(): void
    {
        $other = User::factory()->create();
        $other->assignRole(Roles::SHAHIDAR);
        $this->regular();
        $this->actingAs($other, 'sanctum')->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'tomorrow', 'meal_slot' => 'lunch', 'serve' => false, 'reason' => 'অসুস্থ'])
            ->assertNotFound();
    }

    public function test_a_cook_who_said_no_cooks_today_after_all_and_her_customers_boxes_come_back(): void
    {
        $c = $this->regular();
        $this->at('2026-11-09 07:00');
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => false, 'reason' => 'গ্যাস নেই'])->assertOk();
        $this->assertSame(OrderStatus::Cancelled, Order::where('customer_id', $c->id)->sole()->status);
        // The cook's day was off: after the post is gone (hidden) it comes back.
        Post::query()->update(['status' => 'hidden']);

        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => true, 'title' => 'ডাল, ভাত', 'price_taka' => 90, 'reason' => 'গ্যাস এসেছে'])->assertOk();
        $order = Order::where('customer_id', $c->id)->sole();
        $this->assertSame([OrderStatus::Booked, 9000, 'ডাল, ভাত'], [$order->status, $order->food_paisa, $order->title]);
    }

    public function test_the_admin_adds_a_box_today_on_a_full_post_and_the_post_grows(): void
    {
        $this->regular();
        $late = $this->regular(['meal_slots' => ['dinner']]); // not a lunch customer at all
        $this->at('2026-11-09 07:00');
        $post = $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->assertSame([1, 0, 0], [$post->plates_total, $post->plates_left, $post->held_plates]);
        $this->at('2026-11-09 11:30');

        $this->actingAs($this->admin, 'sanctum');
        $order = app(DayOverride::class)->customerToday($late, MealSlot::Lunch, true, $this->admin, 'অতিথি এসেছে');
        $this->assertSame([OrderStatus::Booked, 12000], [$order->status, $order->food_paisa]);
        $this->assertSame(2, $post->fresh()->plates_total);
        $this->assertTrue(Remark::where('user_id', $late->user_id)->where('body', 'like', '%অতিথি এসেছে%')->exists());
    }

    public function test_a_customer_is_added_tomorrow_on_a_day_that_is_not_theirs_and_is_booked_in_the_morning(): void
    {
        // 10 Nov 2026 is a Tuesday (2); this customer eats Fridays only.
        $c = $this->regular(['weekdays' => [5]]);
        $this->at('2026-11-09 23:00'); // after 10pm
        $this->asAm()->postJson("/api/v1/shahidar/customers/{$c->id}/override", ['day' => 'tomorrow', 'meal_slot' => 'lunch', 'taking' => true, 'reason' => 'অফিসে মিটিং'])
            ->assertOk()->assertJsonPath('data.customers.0.meals.0.coming', true);

        $this->at('2026-11-10 06:00');
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->sole()->status);
    }

    public function test_tomorrows_menu_after_9pm_tells_the_customers_again(): void
    {
        $this->regular();
        $this->at('2026-11-09 20:00');
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'বিরিয়ানি', 'price_taka' => 150])->assertOk();
        $this->at('2026-11-09 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $told = CookMenu::sole()->customers_told_at;
        $this->assertNotNull($told);

        $this->at('2026-11-09 21:40');
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'tomorrow', 'meal_slot' => 'lunch', 'serve' => true, 'title' => 'তেহারি', 'price_taka' => 140, 'reason' => 'গৃহিণী ফোনে বললেন'])->assertOk();
        $menu = CookMenu::sole();
        $this->assertSame(['তেহারি', 14000], [$menu->title, $menu->price_paisa]);
        $this->assertTrue($menu->customers_told_at->gt($told));
    }

    public function test_tomorrow_off_for_the_cook_after_9pm(): void
    {
        $this->regular();
        $this->at('2026-11-09 22:30');
        $this->asAm()->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/override", ['day' => 'tomorrow', 'meal_slot' => 'lunch', 'serve' => false, 'reason' => 'অসুস্থ'])->assertOk();
        $this->assertFalse(CookDay::serving($this->kitchen, '2026-11-10'));
    }

    public function test_today_no_for_a_customer_cancels_the_box(): void
    {
        $c = $this->regular();
        $this->at('2026-11-09 07:00');
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->at('2026-11-09 11:00');
        $this->asAm()->postJson("/api/v1/shahidar/customers/{$c->id}/override", ['day' => 'today', 'meal_slot' => 'lunch', 'taking' => false, 'reason' => 'বাইরে আছেন'])->assertOk();
        $this->assertSame(OrderStatus::Cancelled, Order::where('customer_id', $c->id)->sole()->status);
    }

    public function test_the_admin_uses_the_view_page_actions(): void
    {
        $c = $this->regular();
        $this->at('2026-11-09 07:00');
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120);
        $this->at('2026-11-09 11:00');
        $this->actingAs($this->admin);

        Livewire::test(ViewKitchen::class, ['record' => $this->kitchen->getRouteKey()])
            ->callAction('dayOverride', ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => 'yes', 'title' => 'খিচুড়ি', 'price_taka' => 100, 'reason' => 'বাজারে মাছ নেই'])
            ->assertHasNoActionErrors();
        $this->assertSame(10000, Order::where('customer_id', $c->id)->sole()->food_paisa);

        Livewire::test(ViewCustomer::class, ['record' => $c->getRouteKey()])
            ->callAction('dayOverride', ['day' => 'today', 'meal_slot' => 'lunch', 'taking' => 'no', 'reason' => 'বাইরে আছেন'])
            ->assertHasNoActionErrors();
        $this->assertSame(OrderStatus::Cancelled, Order::where('customer_id', $c->id)->sole()->status);
    }
}
