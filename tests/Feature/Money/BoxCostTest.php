<?php

namespace Tests\Feature\Money;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Kitchens\CookDay;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\CustomerPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoxCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_shares_round_the_customer_up_to_a_taka_and_add_up_to_the_box(): void
    {
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $this->assertSame(['customer' => 900, 'cook' => 600], BoxCost::perPlate());

        AppSetting::put(BoxCost::KEY, ['paisa' => 1250, 'cook_pct' => 40]); // 60% = 7.50 → ৳8
        $this->assertSame(['customer' => 800, 'cook' => 450], BoxCost::perPlate());

        AppSetting::put(BoxCost::KEY, ['paisa' => 0, 'cook_pct' => 40]);
        $this->assertSame(['customer' => 0, 'cook' => 0], BoxCost::perPlate());
    }

    public function test_customer_price_and_cook_share_include_the_box(): void
    {
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $this->assertSame(12000 + CustomerPrice::delivery(null) + 900, CustomerPrice::plate(12000, null));

        $b = app(CookFees::class)->breakdown(null, 12000);
        $this->assertSame(600, $b['box']);
        $this->assertSame(12000 - $b['platform'] - $b['delivery'] - 600, $b['cook']);
        $this->assertSame(0, app(CookFees::class)->breakdown(null, 12000, 1, delivered: false)['box']);
        $this->assertSame(600, app(CookFees::class)->forApp(null)['box']['value']);
    }

    private int $seq = 0;

    private function order(array $over): Order
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id]);

        return Order::create($over + [
            'service_date' => '2026-12-20', 'seq' => ++$this->seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $kitchen->id,
            'customer_id' => $customer->id, 'delivery_fee_paisa' => 2000, 'status' => OrderStatus::Booked,
        ]);
    }

    public function test_new_delivered_boxes_get_the_shares_and_old_boxes_keep_their_money(): void
    {
        $old = $this->order(['plates' => 2, 'food_paisa' => 24000]);
        $this->assertSame(0, (int) $old->box_customer_paisa);

        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $old->update(['plates' => 3, 'food_paisa' => 36000]);
        $this->assertSame(0, (int) $old->fresh()->box_customer_paisa);

        $new = $this->order(['plates' => 2, 'food_paisa' => 24000]);
        $this->assertSame(1800, (int) $new->box_customer_paisa);
        $this->assertSame(1200, (int) $new->box_cook_paisa);
        $this->assertSame((int) $new->food_paisa + (int) $new->delivery_fee_paisa + (int) $new->receiver_paisa + (int) $new->offer_paisa + 1800, $new->totalPaisa());

        $new->update(['plates' => 3, 'food_paisa' => 36000]);
        $this->assertSame(2700, (int) $new->fresh()->box_customer_paisa);
        $this->assertSame(1800, (int) $new->fresh()->box_cook_paisa);

        $pickup = $this->order(['plates' => 1, 'food_paisa' => 12000, 'payment_method' => 'cash_to_cook']);
        $this->assertSame(0, (int) $pickup->box_customer_paisa + (int) $pickup->box_cook_paisa);
    }

    public function test_the_cook_menu_form_gets_her_box_share(): void
    {
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $k = Kitchen::factory()->create();
        $fees = app(CookDay::class)->page($k)['fees'];
        $this->assertSame(['type' => 'fixed', 'value' => 600], $fees['box']);
    }
}
