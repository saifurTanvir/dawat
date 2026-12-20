<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\PairingsPage;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\PairingTemp;
use App\Models\Post;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\OfficeRounds;
use App\Services\Regular\TempCook;
use App\Support\Roles;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner (20 Dec): a pair goes to another cook for a few days and comes back by itself — home and office customers. */
class TempCookTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private User $admin;

    private User $am;

    private Kitchen $milli;

    private Kitchen $moni;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.orders.sms' => false]);
        $this->at('2026-11-18 09:00');
        $this->area = Area::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->am = User::factory()->create(['name' => 'করিম']);
        $this->am->assignRole(Roles::SHAHIDAR);
        $this->am->shahidarAreas()->attach($this->area);
        $this->milli = Kitchen::factory()->approved()->create(['display_name' => 'মিলির রান্নাঘর', 'area_id' => $this->area->id, 'daily_plates' => 3]);
        $this->moni = Kitchen::factory()->approved()->create(['display_name' => 'মনির রান্নাঘর', 'area_id' => $this->area->id, 'daily_plates' => 3]);
    }

    private function at(string $t): void
    {
        $this->travelTo(Carbon::parse($t, 'Asia/Dhaka'));
    }

    private function customer(array $extra = []): Customer
    {
        $c = Customer::factory()->create($extra + ['area_id' => $this->area->id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        app(PairCustomer::class)($c, $this->milli, $this->am, $this->admin);

        return $c->fresh();
    }

    private function postFor(Kitchen $k, int $price = 12000): Post
    {
        $p = Post::factory()->create(['kitchen_id' => $k->id, 'meal_slot' => MealSlot::Lunch, 'plates_total' => 5, 'plates_left' => 5, 'price_paisa' => $price]);
        app(BookingPlanner::class)->bookForPost($p);

        return $p;
    }

    private function plan(Customer $c, string $from, int $days, bool $moveToday = false, bool $cover = false): PairingTemp
    {
        return app(TempCook::class)->plan($c, $this->moni, $this->am, $from, $days, 'মিলি আপা অসুস্থ', $this->admin, $moveToday, $cover);
    }

    public function test_starting_tomorrow_switches_the_afternoon_before_and_comes_back_after_the_last_day(): void
    {
        $c = $this->customer();
        $t = $this->plan($c, '2026-11-19', 2);
        $this->assertSame('planned', $t->status);
        $this->assertSame($this->milli->id, $c->pairing()->first()->kitchen_id); // not yet

        $this->at('2026-11-18 15:05');               // "কাল খাবার দেবেন?" time
        Artisan::call('pairings:temp');
        $this->assertSame('active', $t->fresh()->status);
        $this->assertSame($this->moni->id, $c->pairing()->first()->kitchen_id);
        $this->assertSame(0, Order::where('customer_id', $c->id)->count()); // nothing booked today by the switch

        $this->at('2026-11-19 09:00');               // day 1: the stand-in's post books the box
        $this->postFor($this->moni);
        $this->assertSame($this->moni->id, Order::where('customer_id', $c->id)->sole()->kitchen_id);

        $this->at('2026-11-20 15:05');               // last day, afternoon: back for tomorrow
        Artisan::call('pairings:temp');
        $this->assertSame('returned', $t->fresh()->status);
        $back = $c->pairing()->first();
        $this->assertSame([$this->milli->id, $this->am->id], [$back->kitchen_id, $back->shahidar_id]);
        $this->assertSame(3, Pairing::where('customer_id', $c->id)->count()); // history: own → stand-in → own
        $this->assertStringContainsString('অস্থায়ী গৃহিণী', Pairing::where('customer_id', $c->id)->orderBy('id')->first()->end_reason);
    }

    public function test_starting_today_can_move_todays_booked_box_to_the_stand_in(): void
    {
        $c = $this->customer();
        $this->postFor($this->milli);
        $this->postFor($this->moni);
        $old = Order::where('customer_id', $c->id)->sole();
        $this->assertSame($this->milli->id, $old->kitchen_id);

        $t = $this->plan($c, '2026-11-18', 1, moveToday: true);
        $this->assertSame('active', $t->status);
        // the box (one per customer, meal and day) now comes from the stand-in
        $box = Order::where('customer_id', $c->id)->whereDate('service_date', '2026-11-18')->sole();
        $this->assertSame([$this->moni->id, OrderStatus::Booked], [$box->kitchen_id, $box->status]);
        $this->assertSame(5, Post::where('kitchen_id', $this->milli->id)->sole()->plates_left); // her plate is free again

        // without moving, today's box stays with her own cook
        $d = $this->customer();
        $this->postFor($this->milli);
        $box = Order::where('customer_id', $d->id)->sole();
        app(TempCook::class)->plan($d, $this->moni, $this->am, '2026-11-18', 1, 'মিলি আপা অসুস্থ', $this->admin);
        $this->assertSame(OrderStatus::Booked, $box->fresh()->status);
        $this->assertSame(1, Order::where('customer_id', $d->id)->count());
    }

    public function test_an_office_customer_goes_round_the_stand_in_and_comes_back(): void
    {
        $contact = User::factory()->create();
        $office = Company::create(['name' => 'ABC', 'address' => 'লেভেল ৫', 'area_id' => $this->area->id, 'contact_user_id' => $contact->id]);
        $c = $this->customer(['company_id' => $office->id]);
        $this->plan($c, '2026-11-18', 1);
        $this->postFor($this->moni);

        $o = Order::where('customer_id', $c->id)->sole();
        $this->assertSame($this->moni->id, $o->kitchen_id);
        $this->assertNotNull($o->office_drop_id);   // grouped with the office as before
        $stops = app(OfficeRounds::class)->plan($o->officeDrop, $this->am);
        $this->assertContains($this->moni->id, $stops->pluck('kitchen_id')->all()); // the round goes to the stand-in's house

        $this->at('2026-11-19 08:00');
        Artisan::call('pairings:temp');
        $this->assertSame($this->milli->id, $c->pairing()->first()->kitchen_id);
    }

    public function test_the_price_help_holds_the_customer_at_their_highest_only_on_those_days(): void
    {
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]);
        AppSetting::put(BoxCost::KEY, ['paisa' => 1000, 'cook_pct' => 0]);
        $c = $this->customer(['max_price_paisa' => 12000]);
        $this->postFor($this->moni, 15000);                      // her price shows up in CookDay::price
        $this->assertNotNull(TempCook::priceGap($c, $this->moni));

        $this->at('2026-11-19 07:00');
        $t = $this->plan($c, '2026-11-19', 1, cover: true);
        $this->assertNotNull($t->offer_grant_id);
        $this->postFor($this->moni, 15000);
        $o = Order::where('customer_id', $c->id)->whereDate('service_date', '2026-11-19')->sole();
        $this->assertSame(OrderStatus::Booked, $o->status);   // no price question
        $this->assertSame(12000, $o->totalPaisa());
    }

    public function test_rules_and_ending_early(): void
    {
        $c = $this->customer();
        foreach ([[$this->milli, 'এখনকার'], [$this->moni, null]] as [$k, $msg]) {
            if ($msg) {
                try {
                    app(TempCook::class)->plan($c, $k, $this->am, '2026-11-19', 1, 'কারণ আছে', $this->admin);
                    $this->fail('same cook');
                } catch (ValidationException $e) {
                    $this->assertStringContainsString($msg, collect($e->errors())->flatten()->first());
                }
            }
        }
        $t = $this->plan($c, '2026-11-19', 3);
        $this->expectsValidation(fn () => $this->plan($c, '2026-11-25', 1));       // one at a time

        app(TempCook::class)->finish($t, $this->admin, 'আগেই শেষ');               // not started: dropped
        $this->assertSame('cancelled', $t->fresh()->status);
        $this->assertSame($this->milli->id, $c->pairing()->first()->kitchen_id);

        $t2 = $this->plan($c, '2026-11-18', 3);                                     // started now
        app(TempCook::class)->finish($t2, $this->admin, 'আগেই শেষ');
        $this->assertSame(['returned', $this->milli->id], [$t2->fresh()->status, $c->pairing()->first()->kitchen_id]);

        // someone re-pairs by hand meanwhile: that stands, nothing is pulled back
        $t3 = $this->plan($c, '2026-11-18', 3);
        $third = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        app(PairCustomer::class)($c, $third, $this->am, $this->admin, 'গ্রাহক এঁকে চান');
        $this->at('2026-11-22 08:00');
        Artisan::call('pairings:temp');
        $this->assertSame('superseded', $t3->fresh()->status);
        $this->assertSame($third->id, $c->pairing()->first()->kitchen_id);
    }

    public function test_her_own_cook_takes_her_back_even_if_her_plates_filled_meanwhile(): void
    {
        $this->milli->update(['daily_plates' => 1]);
        $c = $this->customer();
        $this->plan($c, '2026-11-18', 1);
        $other = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch'], 'plates' => 1]);
        app(PairCustomer::class)($other, $this->milli, $this->am, $this->admin);   // her plate went meanwhile
        $this->at('2026-11-19 08:00');
        Artisan::call('pairings:temp');
        $this->assertSame($this->milli->id, $c->pairing()->first()->kitchen_id);
    }

    public function test_the_admin_sets_it_from_the_pairs_page_and_the_customer_page(): void
    {
        $c = $this->customer();
        $this->actingAs($this->admin);
        Livewire::test(PairingsPage::class)
            ->callAction(TestAction::make('tempCook')->table($c), ['kitchen_id' => $this->moni->id, 'shahidar_id' => $this->am->id, 'from' => '2026-11-19', 'days' => 2, 'reason' => 'মিলি আপা বেড়াতে'])
            ->assertHasNoFormErrors()->assertNotified();
        $t = PairingTemp::sole();
        $this->assertSame(['planned', '2026-11-20'], [$t->status, $t->ends_on->toDateString()]);
        Livewire::test(PairingsPage::class)->assertSee('অস্থায়ী: মনির রান্নাঘর');

        Livewire::test(ViewCustomer::class, ['record' => $c->getKey()])->callAction('tempCookEnd');
        $this->assertSame('cancelled', $t->fresh()->status);
    }

    private function expectsValidation(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected a refusal');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }
}
