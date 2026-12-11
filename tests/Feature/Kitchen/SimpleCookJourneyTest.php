<?php

namespace Tests\Feature\Kitchen;

use App\Actions\PlaceOrder;
use App\Enums\OrderStatus;
use App\Filament\Pages\DeliveryFeesPage;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Geo\LaunchZones;
use App\Services\Kitchens\CookActions;
use App\Services\Kitchens\CookDay;
use App\Services\Money\CookFees;
use App\Services\Money\CustomerPrice;
use App\Services\Money\DeliveryFees;
use App\Services\Orders\Settlements;
use App\Support\Roles;
use Database\Seeders\TagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\MenuTheNightBefore;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** The simple cook journey (owner, 3 Dec): আজকের কাজ, টাকার হিসাব, পাওয়া টাকা. */
class SimpleCookJourneyTest extends TestCase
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
        $this->seed(TagSeeder::class);
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        // Sunday 8 Nov 2026 in Dhaka.
        $this->at('2026-11-08 08:30');
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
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

    public function test_tomorrow_can_be_changed_only_from_3pm_to_9pm_and_the_answer_carries_on(): void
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
        $this->at('2026-11-08 20:59');
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => true])->assertOk();
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertOk();
        // F162 (owner, 7 Dec): 9pm, with tomorrow's menu.
        $this->at('2026-11-08 21:00');
        $this->cook()->putJson('/api/v1/my/day/tomorrow', ['serving' => true])->assertUnprocessable();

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

    public function test_she_sends_tomorrows_dish_and_price_by_9pm_and_it_is_posted_at_7am(): void
    {
        // F162 (owner, 7 Dec): the day before, by 9pm; the boxes are booked next morning.
        $c = $this->regular(['lunch', 'dinner'], 2);
        $c->forceFill(['max_price_paisa' => 10000])->save(); // ৳100: tomorrow's price is over it

        $this->at('2026-11-08 20:00');
        $page = $this->cook()->getJson('/api/v1/my/day')->assertOk()->json('data.tomorrow');
        $this->assertSame(['lunch', 'dinner'], array_column($page['slots'], 'meal_slot'));
        $this->assertSame(2, $page['slots'][0]['plates']);
        $this->assertTrue($page['slots'][0]['can_send']);

        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মুরগির ঝোল, ডাল', 'price_taka' => 120])->assertOk()
            ->assertJsonPath('data.tomorrow.slots.0.menu', 'ভাত, মুরগির ঝোল, ডাল');
        $this->assertSame(0, Post::count());
        // Sent again before 9pm: the same menu changes.
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'খিচুড়ি, ডিম', 'price_taka' => 130])->assertOk()
            ->assertJsonPath('data.tomorrow.slots.0.price_taka', 130);
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি, ডাল', 'price_taka' => 100])->assertOk();
        $this->assertSame(2, CookMenu::count());

        // The customer sees tomorrow's dish and price (cook's price + delivery) right away. F180: a home box's trip, ৳100 at least, over 2 plates.
        $meals = $this->actingAs($c->user, 'sanctum')->getJson('/api/v1/my/meals')->assertOk()->json('data.tomorrow.meals');
        $this->assertSame(['খিচুড়ি, ডিম', 130 + 50, true], [$meals[0]['menu'], $meals[0]['price_taka'], $meals[0]['over_limit']]);

        $this->at('2026-11-08 21:00');
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 120])->assertUnprocessable();
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertNotNull(CookMenu::where('meal_slot', 'lunch')->sole()->customers_told_at);

        // Monday 7am: posted, boxes booked at her price — no price question in the morning.
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $post = Post::where('meal_slot', 'lunch')->sole();
        $this->assertSame([13000, 'cook', 'খিচুড়ি, ডিম'], [$post->price_paisa, $post->source, $post->title]);
        $order = Order::where('customer_id', $c->id)->where('meal_slot', 'lunch')->sole();
        $this->assertSame(OrderStatus::Booked, $order->status);
        $this->assertSame(26000, $order->food_paisa);
        $this->assertSame(1500 * 2, $order->platform_fee_paisa);
        $this->cook()->getJson('/api/v1/my/day')->assertJsonPath('data.today.slots.0.menu', 'খিচুড়ি, ডিম')
            ->assertJsonPath('data.today.slots.0.can_send', false);
        // Run again: nothing twice.
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(2, Post::count());
    }

    public function test_at_9pm_unsent_meals_get_her_last_price_and_go_out_at_7am(): void
    {
        $c = $this->regular(['dinner']);
        // Saturday's dinner was ৳110: Monday's takes her last price.
        $this->at('2026-11-07 08:00');
        $this->menuToday($this->kitchen, 'dinner', 'রুটি, ডাল', 110);
        $this->at('2026-11-08 20:30');
        $this->artisan('cook-days remind')->assertSuccessful()->expectsOutputToContain('done: 1');
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $menu = CookMenu::whereDate('date', '2026-11-09')->sole();
        $this->assertSame([CookDay::AUTO_TITLE, 11000, true], [$menu->title, $menu->price_paisa, $menu->auto]);

        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $post = Post::latest('id')->first();
        $this->assertSame(CookDay::AUTO_TITLE, $post->title);
        $this->assertSame(11000, $post->price_paisa);
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->whereDate('service_date', '2026-11-09')->sole()->status);
        $this->cook()->getJson('/api/v1/my/day')->assertJsonPath('data.today.slots.0.auto_posted', true)
            ->assertJsonPath('data.today.slots.0.menu', null);
    }

    public function test_the_price_is_required_and_she_sees_what_she_gets(): void
    {
        $this->regular();
        $this->cook()->getJson('/api/v1/my/day')->assertOk()
            ->assertJsonPath('data.tomorrow.slots.0.price_taka', null)
            ->assertJsonPath('data.fees.platform', ['type' => 'fixed', 'value' => 1500]);
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত'])->assertUnprocessable()
            ->assertJsonPath('errors.price_taka.0', 'এক প্লেটের দাম লিখুন।');

        // Never sent a price: 9pm can't set one for her, the team is told; nothing goes up at 7am.
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertSame(0, CookMenu::count());
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(0, Post::count());
    }

    public function test_one_or_two_photos_optional_and_no_old_photo_on_a_new_dish(): void
    {
        $this->regular(['lunch', 'dinner']);
        $this->cook()->post('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ', 'price_taka' => 120,
            'images' => [UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.jpg', 800, 600)]], ['Accept' => 'application/json'])->assertOk();
        $this->cook()->getJson('/api/v1/my/day')->assertJsonCount(2, 'data.tomorrow.slots.0.images');

        $this->cook()->post('/api/v1/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 100,
            'images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg')]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.images.0', 'সর্বোচ্চ ২টা ছবি দেওয়া যাবে।');
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 100])->assertOk();

        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(2, Post::where('meal_slot', 'lunch')->sole()->images()->count());
        $this->assertSame(0, Post::where('meal_slot', 'dinner')->sole()->images()->count());
        $this->cook()->getJson('/api/v1/my/day')->assertJsonCount(2, 'data.today.slots.0.images');
    }

    public function test_food_ready_only_in_its_hours_and_tells_the_area_manager(): void
    {
        $c = $this->regular();
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, ডাল', 120);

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
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, ইলিশ', 120);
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
        $this->menuToday($this->kitchen, 'lunch', 'ভাত', 120);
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
        $this->menuToday($this->kitchen, 'lunch', 'ভাত', 120);
        $o = Order::where('customer_id', $c->id)->sole();
        $o->forceFill(['status' => OrderStatus::Delivered, 'kitchen_id' => Kitchen::factory()->approved()->create()->id])->save();
        $this->cook()->postJson("/api/v1/my/money/{$o->id}/received")->assertNotFound();
    }

    public function test_all_lines_received_at_once(): void
    {
        $c = $this->regular(['lunch', 'dinner']);
        $this->menuToday($this->kitchen, 'lunch', 'ভাত', 120);
        $this->menuToday($this->kitchen, 'dinner', 'রুটি', 100);
        Order::where('customer_id', $c->id)->get()->each(fn (Order $o) => $o->forceFill(['status' => OrderStatus::Delivered])->save());
        $this->cook()->getJson('/api/v1/my/money')->assertJsonPath('data.due.total_paisa', 10500 + 8500);

        $this->cook()->postJson('/api/v1/my/money/received-all')->assertOk()
            ->assertJsonPath('data.due.total_paisa', 0)
            ->assertJsonPath('data.paid.total_paisa', 19000);
        $this->assertSame(2, Settlement::whereNotNull('cook_confirmed_at')->count());
    }

    public function test_delivery_charge_for_everyone_zone_or_area(): void
    {
        $badda = Area::factory()->create(['name' => 'উত্তর বাড্ডা', 'delivery_fee_paisa' => null]);
        $mirpur = Area::factory()->create(['name' => 'মিরপুর ১', 'delivery_fee_paisa' => null]);
        $own = Area::factory()->create(['name' => 'নিজের এলাকা', 'delivery_fee_paisa' => 4000]);
        AppSetting::put(DeliveryFees::KEY, ['global' => 2000, 'zones' => ['মিরপুর' => 3000]]);

        $this->assertSame(2000, CustomerPrice::delivery($badda));
        $this->assertSame(3000, CustomerPrice::delivery($mirpur));
        $this->assertSame(4000, CustomerPrice::delivery($own));
        $this->assertSame(12000 + 3000, CustomerPrice::plate(12000, $mirpur));

        $this->actingAs($this->admin);
        $zones = array_keys(LaunchZones::GROUPS);
        Livewire::test(DeliveryFeesPage::class)
            ->callAction('edit', ['global' => 25, 'zone_'.array_search('বাড্ডা (টেস্ট অপারেশন)', $zones) => 15])
            ->assertHasNoActionErrors();
        $this->assertSame(1500, CustomerPrice::delivery($badda));
        $this->assertSame(3000, CustomerPrice::delivery($mirpur)); // its zone kept its charge
        $this->assertSame(2500, CustomerPrice::delivery(Area::factory()->create(['name' => 'অন্য কোথাও', 'delivery_fee_paisa' => null])));
    }

    public function test_a_part_taka_delivery_charge_rounds_up(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(DeliveryFeesPage::class)->callAction('edit', ['global' => 12.5])->assertHasNoActionErrors();
        $this->assertSame(1300, AppSetting::get(DeliveryFees::KEY)['global']); // ৳১২.৫ → ৳১৩, not ৳১২
        $this->assertSame(1300, DeliveryFees::fromTaka('12.1'));
        $this->assertSame(1200, DeliveryFees::fromTaka(12));
    }

    public function test_changing_feed_plates_names_regulars_and_buyers_apart(): void
    {
        $this->regular(['lunch']);
        $this->kitchen->forceFill(['daily_plates' => 3])->save();
        $this->at('08:00');
        $post = $this->menuToday($this->kitchen, 'lunch', 'ভাত', 120, 2);
        $post->releaseHeld(); // "খাবার তৈরি"
        foreach ([1, 2] as $i) {
            $buyer = User::factory()->create(['phone' => '0181111111'.$i]);
            app(PlaceOrder::class)($post->fresh(), $buyer, 1, 'self', null, null);
        }
        try {
            app(CookActions::class)->setPlates($post->fresh(), 2);
            $this->fail('more plates than are left was allowed');
        } catch (ValidationException $e) {
            $this->assertSame('বুক হয়ে আছে ৩ প্লেট (নিয়মিত গ্রাহক ১, ক্রেতা ২) — তাই ফিডে সর্বোচ্চ ০ প্লেট বাকি রাখা যাবে।', $e->errors()['plates_left'][0]);
        }
    }

    public function test_the_feed_gets_only_plates_left_over_her_regulars(): void
    {
        $this->regular(['lunch']);
        // Her limit is 1 and her lunch customer takes it: no lunch on the feed, said plainly.
        $page = $this->cook()->getJson('/api/v1/my/day')->assertOk()->json('data.public');
        $lunch = collect($page)->firstWhere('meal_slot', 'lunch');
        $this->assertStringContainsString('সীমা ১ প্লেট', $lunch['why']);
        $this->assertFalse($lunch['can_post']);
        $this->cook()->postJson('/api/v1/my/day/public', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120, 'plates' => 1])
            ->assertUnprocessable()->assertJsonPath('errors.plates.0', $lunch['why']);
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120, 'extra_plates' => 1])
            ->assertUnprocessable();

        // Dinner: no regular customer — up to her limit; F162: nobody sees it until "খাবার তৈরি".
        $this->travel(2)->minutes(); // past the posting throttle
        $this->cook()->postJson('/api/v1/my/day/public', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 90, 'plates' => 2])->assertUnprocessable();
        $this->cook()->postJson('/api/v1/my/day/public', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 90, 'plates' => 1])->assertOk();
        $dinner = Post::where('meal_slot', 'dinner')->sole();
        $this->assertSame([0, 1], [$dinner->plates_left, $dinner->held_plates]);
        $this->assertSame(0, Post::visibleNow()->count());
        $this->at('2026-11-08 17:30');
        $this->cook()->postJson('/api/v1/my/day/ready', ['meal_slot' => 'dinner'])->assertOk()
            ->assertJsonPath('message', 'আশেপাশের ক্রেতারা এখন আপনার খাবার দেখছেন।');
        $this->assertSame(1, $dinner->fresh()->plates_left);
        $this->assertSame(1, Post::visibleNow()->count());

        // The admin gives her 3 a meal: 2 extra lunch plates on tomorrow's menu, for the feed once ready.
        $this->kitchen->user->kitchen->forceFill(['daily_plates' => 3])->save(); // the signed-in cook's own copy
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120, 'extra_plates' => 3])->assertUnprocessable();
        $this->cook()->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120, 'extra_plates' => 2])->assertOk()
            ->assertJsonPath('data.tomorrow.slots.0.extra', 2);
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $post = Post::where('meal_slot', 'lunch')->sole();
        $this->assertSame([3, 0, 2], [$post->plates_total, $post->plates_left, $post->held_plates]);
        $this->at('2026-11-09 10:30');
        $this->cook()->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertOk();
        $this->assertSame(2, $post->fresh()->plates_left);
    }

    public function test_home_shows_delivered_meals_with_a_photo_and_what_the_customer_paid(): void
    {
        $this->regular(['lunch', 'dinner']);
        $this->menuToday($this->kitchen, 'lunch', 'ভাত, ইলিশ', 120, 0, [UploadedFile::fake()->image('a.jpg', 800, 600)]);
        $this->menuToday($this->kitchen, 'dinner', 'রুটি', 100);
        Order::query()->get()->each(fn (Order $o) => $o->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()])->save());

        $this->getJson('/api/v1/cooked-lately')->assertOk()
            ->assertJsonCount(1, 'data') // the dinner had no photo
            ->assertJsonPath('data.0.title', 'ভাত, ইলিশ')
            ->assertJsonPath('data.0.paid_paisa', 12000 + 10000) // F180: one plate's home trip, ৳100 at least
            ->assertJsonPath('data.0.day', 'আজ')
            ->assertJsonMissingPath('data.0.location');
    }
}
