<?php

namespace Tests\Feature\Regular;

use App\Enums\OrderStatus;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Offers\Pages\ManageOffers;
use App\Filament\Resources\Orders\Pages\ManageOrders;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\Offers;
use App\Services\Money\ShahidarPay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** F211: offers on a meal — the customer pays less, everyone else is paid as before, Dawat's cost counted apart. */
class OffersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(ShahidarPay::KEY, ['type' => 'percent', 'value' => 10000]); // F259: pay per parcel here
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]); // ৳১৫ a plate
        $this->admin = User::factory()->admin()->create();
    }

    private function box(int $food = 15000, int $fee = 10000, int $plates = 1, ?Customer $c = null, ?Kitchen $k = null, int $day = 0): Order
    {
        return Order::create([
            'customer_id' => ($c ?? Customer::factory()->create())->id, 'kitchen_id' => ($k ?? Kitchen::factory()->create())->id, 'status' => OrderStatus::Booked,
            'service_date' => now('Asia/Dhaka')->addDays($day)->toDateString(), 'seq' => (int) Order::max('seq') + 1, 'meal_slot' => 'lunch', 'plates' => $plates,
            'food_paisa' => $food, 'delivery_fee_paisa' => $fee, 'payment_method' => 'cash',
        ]);
    }

    public function test_half_food_free_delivery_and_no_cook_fee(): void
    {
        $offer = Offer::create(['name' => 'প্রথম সপ্তাহ', 'food_pct' => 50, 'delivery_pct' => 100, 'cook_fee_pct' => 100]);
        $o = $this->box(); // ৳১৫০ food + ৳১০০ delivery = ৳২৫০
        $this->assertSame(25000, $o->totalPaisa());
        $this->assertSame(1500, $o->platform_fee_paisa);

        $o = app(Offers::class)->apply($o, $offer, $this->admin);
        $this->assertSame(-17500, $o->offer_paisa);          // ৳৭৫ + ৳১০০ off
        $this->assertSame(7500, $o->totalPaisa());           // the customer pays ৳৭৫
        $this->assertSame(15000, $o->food_paisa);            // the box's own money unchanged
        $this->assertSame(10000, $o->delivery_fee_paisa);
        $this->assertSame(0, $o->platform_fee_paisa);        // she keeps Dawat's ৳১৫
        $this->assertSame(1500, $o->cook_offer_paisa);
        $this->assertSame(15000, $o->food_paisa - $o->platform_fee_paisa - $o->cook_delivery_paisa); // what she is paid

        $o->forceFill(['shahidar_id' => User::factory()->create()->id, 'status' => OrderStatus::Delivered])->save();
        $this->assertSame(10000, $o->fresh()->shahidar_fee_paisa); // the rider on the real ৳১০০
        $this->assertSame(['boxes' => 1, 'customer' => 17500, 'cook' => 1500, 'total' => 19000], Offers::cost($offer));
    }

    public function test_taking_the_offer_off_and_a_later_delivery_change(): void
    {
        $offer = Offer::create(['name' => 'ডেলিভারি অর্ধেক', 'delivery_pct' => 50]);
        $o = app(Offers::class)->apply($this->box(), $offer, $this->admin);
        $this->assertSame(-5000, $o->offer_paisa);
        $o->forceFill(['delivery_fee_paisa' => 12600])->save(); // an office trip settles
        $this->assertSame(-6300, $o->fresh()->offer_paisa);
        $this->assertSame(1500, $o->fresh()->platform_fee_paisa);

        $o = app(Offers::class)->apply($o->fresh(), null, $this->admin);
        $this->assertSame([0, 0, 1500, 27600], [$o->offer_paisa, $o->cook_offer_paisa, $o->platform_fee_paisa, $o->totalPaisa()]);
    }

    public function test_a_paid_box_cannot_get_an_offer(): void
    {
        $o = $this->box();
        $o->forceFill(['paid_at' => now()])->save();
        $this->expectException(ValidationException::class);
        app(Offers::class)->apply($o, Offer::create(['name' => 'x', 'food_pct' => 10]), $this->admin);
    }

    public function test_admin_pages(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ManageOffers::class)->callAction('create', ['name' => 'অর্ধেক দাম', 'food_pct' => 50, 'delivery_pct' => 100, 'cook_fee_pct' => 0, 'active' => true])
            ->assertHasNoActionErrors();
        $offer = Offer::firstOrFail();
        $o = $this->box();
        Livewire::test(ManageOrders::class)->callTableAction('offer', $o, ['offer_id' => $offer->id])->assertHasNoTableActionErrors();
        $this->assertSame(7500, $o->fresh()->totalPaisa());
        Livewire::test(ManageOffers::class)->assertOk()->assertSee('৳১৭৫');
    }

    public function test_an_offer_for_some_days_reaches_boxes_made_now_and_later(): void
    {
        $offer = Offer::create(['name' => 'এক সপ্তাহ', 'food_pct' => 50, 'delivery_pct' => 100]);
        $c = Customer::factory()->create();
        $today = $this->box(c: $c);                       // already made
        app(Offers::class)->grant($offer, $c, now('Asia/Dhaka')->toDateString(), 3, $this->admin);
        $this->assertSame(7500, $today->fresh()->totalPaisa());

        $later = $this->box(c: $c, day: 2);               // made later, inside the days
        $this->assertSame($offer->id, $later->offer_id);
        $this->assertSame(7500, $later->totalPaisa());
        $after = $this->box(c: $c, day: 3);               // after the days
        $this->assertNull($after->offer_id);
        $this->assertSame(25000, $after->totalPaisa());

        app(Offers::class)->stop(Offers::current($c)->first());
        $this->assertNull($today->fresh()->offer_id);
        $this->assertSame(25000, $later->fresh()->totalPaisa());
        $this->assertCount(0, Offers::current($c));
    }

    public function test_a_cook_offer_waives_her_fee_on_every_customer_box(): void
    {
        $offer = Offer::create(['name' => 'গৃহিণীর ফি মাফ', 'cook_fee_pct' => 100]);
        $k = Kitchen::factory()->create();
        app(Offers::class)->grant($offer, $k, now('Asia/Dhaka')->toDateString(), 30, $this->admin);
        $a = $this->box(k: $k);
        $b = $this->box(k: $k, day: 5);
        foreach ([$a, $b] as $o) {
            $this->assertSame([0, 1500, 25000], [$o->platform_fee_paisa, $o->cook_offer_paisa, $o->totalPaisa()]);
        }
        $this->assertSame(['boxes' => 2, 'customer' => 0, 'cook' => 3000, 'total' => 3000], Offers::cost($offer));
    }

    public function test_grant_pages(): void
    {
        $this->actingAs($this->admin);
        $offer = Offer::create(['name' => 'অর্ধেক', 'food_pct' => 50]);
        $c = Customer::factory()->create();
        Livewire::test(ViewCustomer::class, ['record' => $c->getRouteKey()])
            ->callAction('grantOffer', ['offer_id' => $offer->id, 'from' => now('Asia/Dhaka')->toDateString(), 'days' => 30])
            ->assertHasNoActionErrors();
        $this->assertSame(1, OfferGrant::count());
        Livewire::test(ViewCustomer::class, ['record' => $c->getRouteKey()])
            ->callAction('stopOffer', ['grant_id' => OfferGrant::first()->id])->assertHasNoActionErrors();
        $this->assertSame(0, OfferGrant::count());
    }
}
