<?php

namespace Tests\Feature\Admin;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\OfferCandidates;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** F216: who to give an offer to. */
class OfferCandidatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-18 12:00', 'Asia/Dhaka'));
        $this->actingAs(User::factory()->admin()->create());
    }

    private function customerWithBoxes(array $dates): Customer
    {
        $customer = Customer::factory()->create(['status' => 'active']);
        $shahidar = User::factory()->create();
        $shahidar->assignRole(Roles::SHAHIDAR);
        $kitchen = Kitchen::factory()->approved()->create();
        $pairing = Pairing::create(['customer_id' => $customer->id, 'kitchen_id' => $kitchen->id, 'shahidar_id' => $shahidar->id, 'started_at' => now()]);
        foreach ($dates as $date) {
            Order::create([
                'service_date' => $date, 'seq' => Order::max('seq') + 1, 'meal_slot' => MealSlot::Lunch,
                'kitchen_id' => $kitchen->id, 'customer_id' => $customer->id, 'shahidar_id' => $shahidar->id,
                'pairing_id' => $pairing->id, 'plates' => 1, 'food_paisa' => 15000, 'status' => OrderStatus::Delivered,
            ]);
        }

        return $customer;
    }

    public function test_lists_customers_who_stopped_and_not_those_still_ordering(): void
    {
        $stopped = $this->customerWithBoxes(['2026-12-01', '2026-12-08']);
        $once = $this->customerWithBoxes(['2026-12-10']);
        $active = $this->customerWithBoxes(['2026-12-01', '2026-12-17']);
        $fresh = $this->customerWithBoxes(['2026-12-17']);

        Livewire::test(OfferCandidates::class)
            ->assertCanSeeTableRecords([$stopped, $once])
            ->assertCanNotSeeTableRecords([$active, $fresh]);
    }

    public function test_cooks_tab_lists_pinned_cooks_with_no_box_in_two_weeks(): void
    {
        $idle = Kitchen::factory()->approved()->at(23.78, 90.42)->create();
        $busy = $this->customerWithBoxes(['2026-12-17']);
        $busyKitchen = Order::where('customer_id', $busy->id)->first()->kitchen;
        $busyKitchen->location = $idle->location;
        $busyKitchen->save();

        Livewire::withQueryParams(['list' => 'cooks'])->test(OfferCandidates::class)
            ->assertCanSeeTableRecords([$idle])
            ->assertCanNotSeeTableRecords([$busyKitchen]);
    }

    public function test_a_customer_with_an_offer_running_is_left_out(): void
    {
        $stopped = $this->customerWithBoxes(['2026-12-01']);
        $offer = Offer::create(['name' => 'ফিরে আসুন', 'food_pct' => 50, 'delivery_pct' => 0, 'cook_fee_pct' => 0, 'active' => true]);
        OfferGrant::create(['offer_id' => $offer->id, 'customer_id' => $stopped->id, 'from_date' => '2026-12-18', 'to_date' => '2026-12-24']);

        Livewire::test(OfferCandidates::class)->assertCanNotSeeTableRecords([$stopped]);
    }
}
