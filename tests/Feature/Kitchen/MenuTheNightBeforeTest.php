<?php

namespace Tests\Feature\Kitchen;

use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Orders\BookingPlanner;
use App\Services\Settings\Cutoffs;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F162 (owner, 7 Dec): tomorrow's menu the night before; the feed sees the food when it is ready. */
class MenuTheNightBeforeTest extends TestCase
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
        $this->at('2026-11-08 20:00');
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
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch'], 'plates' => 1] + $extra);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, $this->admin);

        return $c->fresh();
    }

    public function test_a_customer_who_said_no_by_10pm_gets_no_box_and_a_price_over_the_limit_is_not_asked_again(): void
    {
        $eats = $this->regular(['max_price_paisa' => 10000]);
        $skips = $this->regular();
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'বিরিয়ানি', 'price_taka' => 150])->assertOk();
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $this->at('2026-11-08 21:45');
        $this->actingAs($skips->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();

        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $eats->id)->sole()->status); // told at 9pm, no 45-minute question
        $this->assertSame(0, Order::where('customer_id', $skips->id)->count());
    }

    public function test_feed_plates_wait_for_ready_and_a_cancelled_box_waits_with_them(): void
    {
        $c = $this->regular();
        $this->at('2026-11-09 07:00');
        $post = $this->menuToday($this->kitchen, 'lunch', 'ভাত, মাছ', 120, 2);
        $this->assertSame([0, 2, true], [$post->plates_left, $post->held_plates, $post->hold_until_ready]);
        $this->assertSame(0, Post::visibleNow()->count());

        // Her customer cancels before it is ready: the plate waits too, the post stays off the feed.
        app(BookingPlanner::class)->cancel(Order::where('customer_id', $c->id)->sole(), 'customer');
        $post->refresh();
        $this->assertSame([0, 3, PostStatus::SoldOut], [$post->plates_left, $post->held_plates, $post->status]);

        $this->at('2026-11-09 11:00');
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertOk();
        $post->refresh();
        $this->assertSame([3, 0, PostStatus::Live], [$post->plates_left, $post->held_plates, $post->status]);
        $this->assertTrue($post->available_until->greaterThanOrEqualTo(now()->addHours(2)->subMinute()));
        $this->assertSame(1, Post::visibleNow()->count());
    }

    public function test_the_first_night_stays_open_until_midnight_without_pushes_in_the_night(): void
    {
        $c = $this->regular(['max_price_paisa' => 10000]);
        $this->at('2026-12-07 23:30');
        $this->assertSame('24:00', Cutoffs::time('cook_tomorrow_until'));
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'বিরিয়ানি', 'price_taka' => 150])->assertOk();
        $this->actingAs($c->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => true])->assertOk();

        $this->at('2026-12-07 23:59');
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertNull(CookMenu::sole()->customers_told_at);

        // Nobody was told the price at night: the morning asks, as before.
        $this->at('2026-12-08 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Asking, Order::where('customer_id', $c->id)->sole()->status);
        $this->assertSame('21:00', Cutoffs::time('menu_until'));
    }
}
