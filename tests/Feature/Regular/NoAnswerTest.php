<?php

namespace Tests\Feature\Regular;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\AppNotification;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Exceptions\DayOverride;
use App\Services\Otp\OtpPurpose;
use App\Services\Otp\OtpSender;
use App\Services\Regular\NoAnswer;
use App\Services\Settings\Cutoffs;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F266 (owner, 1 Jan 2027): what happens when the customer or the cook says nothing by night; SMS only for login. */
class NoAnswerTest extends TestCase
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
        config(['dawat.no_answer' => true]);
        NoAnswer::save('skip', 'off', '2000-01-01');
        Storage::fake(config('filesystems.media_disk'));
        $this->at('2026-11-08 19:00');
        $this->area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create(['area_id' => $this->area->id, 'daily_plates' => 5]);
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

    private function menu(): void
    {
        $this->actingAs($this->kitchen->user, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ', 'price_taka' => 150])->assertOk();
    }

    public function test_only_a_customer_who_said_yes_gets_food_and_the_other_hears_it(): void
    {
        $yes = $this->regular();
        $silent = $this->regular();
        $goes = $this->regular(['no_answer' => 'goes']); // the other rule, for one person
        $this->menu();
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();

        $page = $this->actingAs($silent->user, 'sanctum')->getJson('/api/v1/my/meals')->assertOk();
        $this->assertNull($page->json('data.tomorrow.meals.0.taking'));
        $this->assertTrue($page->json('data.tomorrow.must_confirm'));
        $this->actingAs($yes->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => true])->assertOk();
        $this->assertTrue($this->actingAs($yes->user, 'sanctum')->getJson('/api/v1/my/meals')->json('data.tomorrow.meals.0.taking'));

        $this->at('2026-11-09 00:00');
        $this->artisan('cook-days apply')->assertSuccessful();
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();

        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $yes->id)->sole()->status);
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $goes->id)->sole()->status);
        $this->assertSame(0, Order::where('customer_id', $silent->id)->count());
        $this->assertTrue(AppNotification::where('user_id', $silent->user_id)->where('title', 'like', 'আজ দুপুরের খাবার যাচ্ছে না%')->exists());
    }

    public function test_the_old_way_when_the_rule_says_food_goes(): void
    {
        NoAnswer::save('goes', 'off', '2000-01-01');
        $silent = $this->regular();
        $this->menu();
        $this->at('2026-11-09 00:00');
        $this->artisan('cook-days apply')->assertSuccessful();
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $silent->id)->sole()->status);
    }

    public function test_no_menu_means_no_food_by_default(): void
    {
        NoAnswer::save('goes', 'off', '2000-01-01');
        $c = $this->regular();
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $this->assertNull(CookMenu::first());
        $this->assertTrue(AppNotification::where('user_id', $c->user_id)->where('title', 'like', 'কাল দুপুরের খাবার যাবে না%')->exists());
        $this->assertTrue(AppNotification::where('user_id', $this->kitchen->user_id)->where('title', 'like', 'কাল দুপুরের রান্না নেই%')->exists());

        $this->at('2026-11-09 00:00');
        $this->artisan('cook-days apply')->assertSuccessful();
        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, Order::where('customer_id', $c->id)->sole()->status);
    }

    public function test_no_menu_repeats_her_last_one_when_set_for_her(): void
    {
        NoAnswer::save('goes', 'off', '2000-01-01');
        $this->kitchen->update(['no_menu' => 'repeat']);
        $c = $this->regular();
        CookMenu::create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-07', 'meal_slot' => 'lunch', 'title' => 'খিচুড়ি, ডিম', 'price_paisa' => 14000]);
        $this->at('2026-11-08 21:00');
        $this->artisan('cook-days close')->assertSuccessful();
        $menu = CookMenu::whereDate('date', '2026-11-09')->sole();
        $this->assertSame(['খিচুড়ি, ডিম', 14000], [$menu->title, $menu->price_paisa]);

        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->sole()->status);
    }

    public function test_sms_goes_only_for_login_codes(): void
    {
        config(['dawat.sms_extra' => false]);
        $sender = app(OtpSender::class);
        $sender->send('01800000001', '', OtpPurpose::OrderBooked, []);
        $sender->send('01800000001', '123456', OtpPurpose::Login);
        $this->assertSame(['login'], SmsLog::pluck('purpose')->all());
    }

    /** Owner (1 Jan 2027): menu by 10pm, "নেব" by midnight — and Customer Experience can still do either any time. */
    public function test_customer_experience_can_do_it_after_the_time(): void
    {
        $this->assertSame([], Cutoffs::save(['menu_until' => '22:00', 'customer_tomorrow_until' => '24:00'], null));
        $this->assertSame(['22:00', '24:00'], [Cutoffs::time('menu_until'), Cutoffs::time('customer_tomorrow_until')]);
        $cx = User::factory()->create();
        $cx->assignRole(Role::findOrCreate('Customer Experience', 'web'));
        $this->assertTrue(DayOverride::mayKitchen($cx, $this->kitchen));

        $c = $this->regular();
        $this->at('2026-11-08 23:00'); // after the cook's time: no menu yet
        app(DayOverride::class)->cookTomorrowMenu($this->kitchen, MealSlot::Lunch, 'ভাত, ডাল', 12000, $cx, 'ফোনে বলেছেন');
        $this->at('2026-11-09 00:00');
        $this->artisan('cook-days apply')->assertSuccessful(); // customer said nothing: skipped
        $this->at('2026-11-09 08:00');
        app(DayOverride::class)->customerToday($c, MealSlot::Lunch, true, $cx, 'ফোনে বলেছেন খাবেন');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(OrderStatus::Booked, Order::where('customer_id', $c->id)->sole()->status);
    }
}
