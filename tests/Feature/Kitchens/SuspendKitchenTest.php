<?php

namespace Tests\Feature\Kitchens;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\User;
use App\Services\Kitchens\SuspendKitchen;
use App\Services\Orders\BookingPlanner;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner (25 Dec, sheet case CS-06): putting a cook on hold cancels her booked boxes. */
class SuspendKitchenTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspending_a_cook_cancels_her_open_boxes_and_takes_her_posts_down(): void
    {
        config(['dawat.orders.sms' => false]);
        $this->travelTo(Carbon::parse('2026-11-18 09:00', 'Asia/Dhaka'));
        $area = Area::factory()->create();
        $admin = User::factory()->admin()->create();
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $c = Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        app(PairCustomer::class)($c, $kitchen, $am, $admin);

        $post = Post::factory()->create(['kitchen_id' => $kitchen->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => 5, 'plates_left' => 5, 'price_paisa' => 12000]);
        app(BookingPlanner::class)->bookForPost($post);
        $order = Order::where('customer_id', $c->id)->sole();
        $this->assertSame(OrderStatus::Booked, $order->status);

        $this->actingAs($admin);
        Livewire::test(ViewKitchen::class, ['record' => $kitchen->getRouteKey()])
            ->callAction('suspend', ['reason' => 'রান্নার মান নিয়ে অভিযোগ'])
            ->assertHasNoActionErrors();

        $this->assertSame(KitchenStatus::Suspended, $kitchen->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(PostStatus::Hidden, $post->fresh()->status);
        // With no other cook around, her customer waits for a new one (F243).
        $this->assertNull($c->fresh()->pairing);
        $this->assertSame(CustomerStatus::Waiting, $c->fresh()->status);
    }

    /** Owner (25 Dec, F243): each of her customers goes to the cook the admin picks, or onto the waiting list. */
    public function test_her_customers_move_to_the_picked_cook_or_wait(): void
    {
        config(['dawat.orders.sms' => false]);
        $this->travelTo(Carbon::parse('2026-11-18 09:00', 'Asia/Dhaka'));
        $area = Area::factory()->create();
        $admin = User::factory()->admin()->create();
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $other = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 1, 'display_name' => 'রুমার রান্নাঘর']);
        $mk = fn () => tap(Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]),
            fn ($c) => app(PairCustomer::class)($c, $kitchen, $am, $admin));
        [$a, $b] = [$mk(), $mk()];

        // The other cook already posted today: the moved customer gets today's box from her.
        $today = Post::factory()->create(['kitchen_id' => $other->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => 3, 'plates_left' => 3, 'price_paisa' => 10000]);

        $this->actingAs($admin);
        $pa = $a->fresh()->pairing->id;
        $pb = $b->fresh()->pairing->id;
        Livewire::test(ViewKitchen::class, ['record' => $kitchen->getRouteKey()])
            ->mountAction('suspend')
            ->assertActionDataSet(["move.$pa" => (string) $other->id, "move.$pb" => (string) $other->id]) // nearest free cook filled in
            ->setActionData(['reason' => 'ছুটিতে', 'move' => [$pa => (string) $other->id, $pb => 'wait']])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($other->id, $a->fresh()->pairing->kitchen_id);
        $this->assertSame($am->id, $a->fresh()->pairing->shahidar_id);
        $this->assertSame($other->id, Order::where('customer_id', $a->id)->where('status', OrderStatus::Booked)->sole()->kitchen_id);
        $this->assertNull($b->fresh()->pairing);
        $this->assertSame(CustomerStatus::Waiting, $b->fresh()->status);
        $this->assertSame(0, Pairing::open()->where('kitchen_id', $kitchen->id)->count());
    }

    public function test_a_cook_with_no_room_left_leaves_the_customer_waiting(): void
    {
        config(['dawat.orders.sms' => false]);
        $area = Area::factory()->create();
        $admin = User::factory()->admin()->create();
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $other = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 1]);
        $cs = collect([1, 2])->map(fn () => tap(Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]),
            fn ($c) => app(PairCustomer::class)($c, $kitchen, $am, $admin)));
        $moves = $cs->mapWithKeys(fn ($c) => [$c->fresh()->pairing->id => $other->id])->all();

        $r = app(SuspendKitchen::class)($kitchen, $admin, 'ছুটিতে', $moves);

        $this->assertCount(1, $r['moved']);
        $this->assertCount(1, $r['full']);
        $this->assertSame(1, Pairing::open()->where('kitchen_id', $other->id)->count());
        $this->assertSame(0, Pairing::open()->where('kitchen_id', $kitchen->id)->count());
        $this->assertStringContainsString('জায়গা না থাকায়', SuspendKitchen::summary($r));
    }
}
