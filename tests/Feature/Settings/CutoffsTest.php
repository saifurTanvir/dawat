<?php

namespace Tests\Feature\Settings;

use App\Filament\Pages\CutoffsPage;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\BotFact;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Otp\OtpPurpose;
use App\Services\Settings\Cutoffs;
use App\Support\Roles;
use Database\Seeders\TagSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** Owner, 5 Dec: cooks' and customers' time limits are set in admin → সময়সীমা. */
class CutoffsTest extends TestCase
{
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

    private function regular(array $slots = ['lunch', 'dinner']): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => $slots]);
        $this->pairAllowingShared($c, $this->kitchen, $this->shahidar, $this->admin);

        return $c->fresh();
    }

    private function set(array $changes): void
    {
        $this->assertSame([], Cutoffs::save([...Cutoffs::all(), ...$changes], $this->admin));
    }

    public function test_defaults_are_the_owners_times(): void
    {
        // F162 (owner, 7 Dec): tomorrow's answer and menu by 9pm (reminder 8:30), customers by 10pm, posts at 7am.
        $this->assertSame(Cutoffs::DEFAULTS['menu_until'], '21:00');
        $all = Cutoffs::all();
        $this->assertSame(['15:00', '21:00', '20:30', '21:00', '07:00', '10:00', '14:00', '17:00', '21:00', 10, '22:00', 14, 45], [
            $all['cook_tomorrow_from'], $all['cook_tomorrow_until'], $all['menu_reminder'], $all['menu_until'], $all['menu_publish'],
            $all['ready_lunch_from'], $all['ready_lunch_to'], $all['ready_dinner_from'], $all['ready_dinner_to'],
            $all['decline_minutes'], $all['customer_tomorrow_until'], $all['customer_days_ahead'], $all['price_ask_minutes'],
        ]);
        $this->assertSame('রাত ৯টা', Cutoffs::clock('cook_tomorrow_until'));
        $this->assertSame('রাত ৯টার', Cutoffs::clockOf('menu_until'));
    }

    public function test_a_window_that_closes_before_it_opens_is_refused(): void
    {
        $errors = Cutoffs::save([...Cutoffs::all(), 'ready_lunch_from' => '14:00', 'ready_lunch_to' => '11:00', 'menu_reminder' => '21:30'], $this->admin);
        $this->assertCount(2, $errors);
        $this->assertSame('10:00', Cutoffs::time('ready_lunch_from'));
        $this->assertNotEmpty(Cutoffs::save([...Cutoffs::all(), 'decline_minutes' => 0], $this->admin));
        // The customer must see the menu before their own deadline.
        $this->assertNotEmpty(Cutoffs::save([...Cutoffs::all(), 'menu_until' => '22:30'], $this->admin));
    }

    public function test_cook_tomorrow_answer_follows_the_admin_window(): void
    {
        $this->set(['cook_tomorrow_from' => '13:00', 'cook_tomorrow_until' => '22:00']);
        $cook = $this->actingAs($this->kitchen->user, 'sanctum');

        $this->at('2026-11-08 12:45');
        $this->assertStringContainsString('দুপুর ১টা থেকে রাত ১০টার মধ্যে', $cook->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertStatus(422)->json('message'));
        $this->at('2026-11-08 13:00');
        $cook->putJson('/api/v1/my/day/tomorrow', ['serving' => false])->assertOk();
        $this->at('2026-11-08 22:00');
        $cook->putJson('/api/v1/my/day/tomorrow', ['serving' => true])->assertStatus(422);
        $this->assertSame('রাত ১০টা', $cook->getJson('/api/v1/my/day')->json('data.tomorrow.closes'));
    }

    public function test_menu_deadline_and_ready_window_follow_the_admin(): void
    {
        $this->regular(['lunch']);
        $this->set(['menu_reminder' => '19:00', 'menu_until' => '20:00', 'ready_lunch_from' => '11:30', 'ready_lunch_to' => '15:00']);
        $cook = $this->actingAs($this->kitchen->user, 'sanctum');

        $this->at('2026-11-08 19:30');
        $cook->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ', 'price_taka' => 120])->assertOk();
        $this->assertSame('রাত ৮টা', $cook->getJson('/api/v1/my/day')->json('data.menu_until'));
        $this->at('2026-11-08 20:00');
        $this->assertStringContainsString('রাত ৮টার মধ্যে', $cook->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, ডাল', 'price_taka' => 120])->assertStatus(422)->json('message'));

        $this->at('2026-11-09 07:00');
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->at('2026-11-09 11:00');
        $this->assertStringContainsString('সকাল ১১:৩০ থেকে বিকেল ৩টা', $cook->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertStatus(422)->json('message'));
        $this->at('2026-11-09 11:30');
        $cook->postJson('/api/v1/my/day/ready', ['meal_slot' => 'lunch'])->assertOk();
    }

    public function test_reminder_close_and_morning_post_run_at_the_admins_minute(): void
    {
        $this->set(['menu_reminder' => '20:15', 'menu_until' => '20:45', 'menu_publish' => '06:30']);
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'cook-days'));
        $due = fn (string $step) => $events->first(fn ($e) => str_contains($e->command, $step))->filtersPass($this->app);

        $this->at('2026-11-08 20:15');
        $this->assertTrue($due('remind'));
        $this->assertFalse($due('close'));
        $this->at('2026-11-08 20:30');
        $this->assertFalse($due('remind'));
        $this->at('2026-11-08 20:45');
        $this->assertTrue($due('close'));
        $this->at('2026-11-09 06:30');
        $this->assertTrue($due('publish'));
    }

    public function test_customer_tomorrow_closes_at_the_admins_time_and_day_off_moves_with_it(): void
    {
        $c = $this->regular();
        $this->set(['customer_tomorrow_until' => '21:00', 'customer_days_ahead' => 7]);
        $as = $this->actingAs($c->user, 'sanctum');

        $this->at('2026-11-08 20:59');
        $as->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => false])->assertOk();
        $this->at('2026-11-08 21:00');
        $this->assertStringContainsString('রাত ৯টার মধ্যে', $as->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => true])->assertStatus(422)->json('message'));
        $this->assertFalse($as->getJson('/api/v1/my/meals')->json('data.tomorrow.open'));

        $as->putJson('/api/v1/my/meals/days/2026-11-09', ['off' => true])->assertStatus(422);
        $as->putJson('/api/v1/my/meals/days/2026-11-10', ['off' => true])->assertOk();
        $as->putJson('/api/v1/my/meals/days/2026-11-16', ['off' => true])->assertStatus(422);

        $days = collect($as->getJson('/api/v1/my/meals/settings')->json('data.days'));
        $this->assertCount(7, $days);
        $this->assertTrue($days->first()['locked']);
        $this->assertFalse($days->get(1)['locked']);
    }

    public function test_feed_order_decline_minutes_and_sms_follow_the_admin(): void
    {
        $this->set(['decline_minutes' => 20]);
        $sms = OtpPurpose::CookNewOrder->message('', ['title' => 'খিচুড়ি', 'plates' => '১', 'box' => '৮-১']);
        $this->assertStringContainsString('২০ মিনিটের মধ্যে', $sms);
    }

    public function test_bot_says_the_time_in_force(): void
    {
        BotFact::create(['audience' => 'cook', 'topic' => 'পরীক্ষা', 'body' => 'রান্নার কথা {{menu_until}}-এর মধ্যে, তৈরি {{ready_dinner_to}}-এর মধ্যে, বাতিল {{decline_minutes}} মিনিটে।', 'is_active' => true]);
        $this->assertStringContainsString('রাত ৯টার মধ্যে, তৈরি রাত ৯টার মধ্যে, বাতিল ১০ মিনিটে', BotFact::promptText());

        $this->set(['menu_until' => '20:30', 'menu_reminder' => '20:00']);
        $this->assertStringContainsString('রাত ৮:৩০-এর মধ্যে', BotFact::promptText());
    }

    public function test_admin_page_saves_and_shows_the_times(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CutoffsPage::class)
            ->assertSee('রাত ৯টা')
            ->callAction('edit', data: [...Cutoffs::all(), 'menu_until' => '21:30'])
            ->assertHasNoActionErrors();
        $this->assertSame('21:30', Cutoffs::time('menu_until'));

        Livewire::test(CutoffsPage::class)->callAction('reset');
        $this->assertSame('21:00', Cutoffs::time('menu_until'));
    }
}
