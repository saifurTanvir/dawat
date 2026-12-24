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
use App\Models\Post;
use App\Models\User;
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
    }
}
