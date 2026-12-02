<?php

namespace Tests\Feature\Kitchen;

use App\Enums\OrderStatus;
use App\Filament\Resources\Kitchens\Pages\EditKitchen;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Services\Money\CookFees;
use App\Services\Orders\Settlements;
use App\Support\Roles;
use Database\Seeders\TagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** The simple cook journey (owner, 3 Dec): আজকের কাজ, টাকার হিসাব, পাওয়া টাকা. */
class SimpleCookJourneyTest extends TestCase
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
        Storage::fake(config('filesystems.media_disk'));
        $this->seed(TagSeeder::class);
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        // Sunday 8 Nov 2026 in Dhaka.
        $this->at('2026-11-08 08:30');
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id, 'regular_price_paisa' => 12000]);
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create(['name' => 'করিম']);
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($this->area);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Dhaka'));
    }

    private function regular(array $slots = ['lunch'], int $plates = 1): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => $slots, 'plates' => $plates]);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, $this->admin);

        return $c->fresh();
    }

    private function cook()
    {
        return $this->actingAs($this->kitchen->user, 'sanctum');
    }

    public function test_tomorrow_can_be_changed_only_from_3pm_to_midnight_and_the_answer_carries_on(): void
    {
        $this->regular();
        $this->cook()->getJson('/api/v1/my/day')->assertOk()
            ->assertJsonPath('data.tomorrow.serving', true)
            ->assertJsonPath('data.tomorrow.editable', false)
            ->assertJsonPath('data.tomorrow.customers.lunch.people', 1);

        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertUnprocessable();

        $this->at('2026-11-08 15:00');
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertOk()
            ->assertJsonPath('data.tomorrow.serving', false);
        $this->at('2026-11-08 23:59');
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => true])->assertOk();
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertOk();

        // Monday: off (locked); Tuesday: carries her last answer.
        $this->at('2026-11-09 09:00');
        $this->cook()->getJson('/api/v1/my/day')->assertOk()
            ->assertJsonPath('data.today.serving', false)
            ->assertJsonPath('data.today.slots', [])
            ->assertJsonPath('data.tomorrow.serving', false);
    }

    public function test_a_day_off_tells_her_customers_after_midnight(): void
    {
        $c = $this->regular();
        $this->at('2026-11-08 16:00');
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertOk();

        $this->at('2026-11-09 00:01');
        $this->artisan('cook-days apply')->assertSuccessful();

        $o = Order::where('customer_id', $c->id)->sole();
        $this->assertSame(OrderStatus::Cancelled, $o->status);
        $this->assertSame('cook', $o->cancelled_by);
    }

    public function test_she_sends_what_she_is_cooking_by_10am_and_it_books_her_customers_at_her_set_price(): void
    {
        $c = $this->regular(['lunch', 'dinner'], 2);

        $page = $this->cook()->getJson('/api/v1/my/day')->assertOk()->json('data.today');
        $this->assertTrue($page['serving']);
        $this->assertSame(['lunch', 'dinner'], array_column($page['slots'], 'meal_slot'));
        $this->assertSame(2, $page['slots'][0]['plates']);
        $this->assertTrue($page['slots'][0]['can_send']);

        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মুরগির ঝোল, ডাল'])->assertOk()
            ->assertJsonPath('data.today.slots.0.menu', 'ভাত, মুরগির ঝোল, ডাল');
        $post = Post::sole();
        $this->assertSame(12000, $post->price_paisa);
        $this->assertSame('cook', $post->source);
        $order = Order::where('customer_id', $c->id)->where('meal_slot', 'lunch')->sole();
        $this->assertSame(24000, $order->food_paisa);

        // Changing it before 10 changes the dish, not a second post.
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'খিচুড়ি, ডিম'])->assertOk();
        $this->assertSame(1, Post::count());
        $this->assertSame('খিচুড়ি, ডিম', $post->fresh()->title);

        $this->at('2026-11-08 10:00');
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি'])->assertUnprocessable();
    }

    public function test_at_10am_unsent_meals_still_go_out(): void
    {
        $c = $this->regular(['dinner']);
        $this->at('2026-11-08 10:00');
        $this->artisan('cook-days close')->assertSuccessful();

        $this->assertSame(CookDay::AUTO_TITLE, Post::sole()->title);
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->sole()->status);
        $this->cook()->getJson('/api/v1/my/day')->assertJsonPath('data.today.slots.0.auto_posted', true)
            ->assertJsonPath('data.today.slots.0.menu', null);
    }

    public function test_no_price_no_post_and_the_team_is_told(): void
    {
        $this->kitchen->update(['regular_price_paisa' => null]);
        $this->regular();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত'])->assertUnprocessable()
            ->assertJsonPath('errors.text.0', 'আপনার খাবারের দাম এখনো ঠিক করা হয়নি। দাওয়াত টিমকে জানানো হয়েছে — ঠিক হলেই পাঠাতে পারবেন।');
        $this->assertSame(0, Post::count());
    }

    public function test_food_ready_only_in_its_hours_and_tells_the_area_manager(): void
    {
        $c = $this->regular();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, ডাল'])->assertOk();

        $this->at('2026-11-08 09:59');
        $this->cook()->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertUnprocessable();
        $this->at('2026-11-08 10:30');
        $this->cook()->getJson('/api/v1/my/day')->assertJsonPath('data.today.slots.0.can_ready', true);
        $this->cook()->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertOk()
            ->assertJsonPath('data.today.slots.0.can_ready', false);
        $this->assertNotNull(Order::where('customer_id', $c->id)->sole()->ready_at);
    }

    public function test_money_lines_receive_history_by_month_and_undo(): void
    {
        $c = $this->regular();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, ইলিশ'])->assertOk();
        $order = Order::where('customer_id', $c->id)->sole();
        $order->forceFill(['status' => OrderStatus::Delivered])->save();

        // The fee changes afterwards: this box keeps the fee it was made with.
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 3000, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);

        $due = $this->cook()->getJson('/api/v1/my/money')->assertOk()->json('data.due');
        $this->assertSame(10500, $due['total_paisa']); // ৳120 − ৳15
        $this->assertSame('ভাত, ইলিশ', $due['rows'][0]['dish']);
        $this->assertSame('দুপুর', $due['rows'][0]['meal']);
        $this->assertSame('রবিবার, ৮ নভে', $due['rows'][0]['day']);

        $this->cook()->postJson("/api/v1/my/money/{$order->id}/received")->assertOk()
            ->assertJsonPath('data.due.total_paisa', 0)
            ->assertJsonPath('data.paid.total_paisa', 10500)
            ->assertJsonPath('data.paid.months.0.label', 'নভেম্বর ২০২৬')
            ->assertJsonPath('data.paid.months.0.rows.0.can_undo', true);
        $s = Settlement::sole();
        $this->assertSame(10500, $s->amount_paisa);
        $this->assertNotNull($s->cook_confirmed_at);
        // The admin's "cooks due" follows.
        $this->assertSame(0, app(Settlements::class)->dueFor($this->kitchen)['payable']);

        // Pressed by mistake: back within 10 minutes.
        $this->cook()->postJson("/api/v1/my/money/{$order->id}/undo")->assertOk()->assertJsonPath('data.due.total_paisa', 10500);
        $this->assertSame(0, Settlement::count());

        $this->cook()->postJson("/api/v1/my/money/{$order->id}/received")->assertOk();
        $this->travel(11)->minutes();
        $this->cook()->postJson("/api/v1/my/money/{$order->id}/undo")->assertUnprocessable();
    }

    public function test_a_payout_the_team_already_made_is_confirmed_from_the_line(): void
    {
        $c = $this->regular();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত'])->assertOk();
        $order = Order::where('customer_id', $c->id)->sole();
        $order->forceFill(['status' => OrderStatus::Delivered])->save();
        $s = app(Settlements::class)->payCook($this->kitchen, $this->admin, 'নগদ');

        $this->cook()->getJson('/api/v1/my/money')->assertJsonPath('data.due.rows.0.paid_by_team', true);
        $this->cook()->postJson("/api/v1/my/money/{$order->id}/received")->assertOk()->assertJsonPath('data.due.total_paisa', 0);
        $this->assertNotNull($s->fresh()->cook_confirmed_at);
        $this->assertSame(1, Settlement::count());
    }

    public function test_another_cooks_box_cannot_be_touched(): void
    {
        $c = $this->regular();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত'])->assertOk();
        $o = Order::where('customer_id', $c->id)->sole();
        $o->forceFill(['status' => OrderStatus::Delivered, 'kitchen_id' => Kitchen::factory()->approved()->create()->id])->save();
        $this->cook()->postJson("/api/v1/my/money/{$o->id}/received")->assertNotFound();
    }

    public function test_admin_sets_her_price_on_the_kitchen(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(EditKitchen::class, ['record' => $this->kitchen->id])
            ->assertFormSet(['regular_price_paisa' => 120])
            ->fillForm(['regular_price_paisa' => 130])->call('save')->assertHasNoFormErrors();
        $this->assertSame(13000, $this->kitchen->fresh()->regular_price_paisa);
    }
}
