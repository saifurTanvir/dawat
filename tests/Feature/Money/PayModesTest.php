<?php

namespace Tests\Feature\Money;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\CustomerPrice;
use App\Services\Money\MoneyControl;
use App\Services\Money\PayModes;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\Billing;
use App\Services\Orders\BookingPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F262 (owner, 31 Dec): flat price for customers, flat pay for cooks, salary or per parcel per area manager. */
class PayModesTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]); // customer ৳9, cook ৳6
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
    }

    private function box(Customer $customer, Kitchen $kitchen, array $over = []): Order
    {
        return Order::create($over + [
            'service_date' => BookingPlanner::today(), 'seq' => ++$this->seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $kitchen->id,
            'customer_id' => $customer->id, 'plates' => 1, 'food_paisa' => 20000, 'delivery_fee_paisa' => 6500, 'status' => OrderStatus::Booked,
        ]);
    }

    public function test_the_defaults_for_new_people(): void
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id]);
        // what the database gives a new customer and cook (factories keep the old ways for older tests)
        Customer::query()->update(['price_mode' => 'flat']);
        Kitchen::query()->update(['cook_pay_paisa' => 12000, 'sets_price' => false]);
        $this->assertSame(20000, PayModes::flatFor($customer->fresh()));
        $this->assertSame(12000, PayModes::cookPay($kitchen->fresh()));
        $this->assertFalse(ShahidarPay::perParcel(User::factory()->create(['am_pay' => null])));
    }

    public function test_a_flat_customer_pays_exactly_their_price_and_the_books_keep_the_parts(): void
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id, 'price_mode' => 'flat', 'flat_price_paisa' => 20000]);

        $o = $this->box($customer, $kitchen);
        $this->assertSame(20000, $o->totalPaisa());                 // ৳200, not 200 + 65 + 9
        $this->assertSame(6500, (int) $o->delivery_fee_paisa);       // the parts stay for the books
        $this->assertSame(900, (int) $o->box_customer_paisa);
        $this->assertSame(-7400, (int) $o->flat_paisa);

        $o->forceFill(['delivery_fee_paisa' => 9000])->save();       // an office trip settles: still ৳200
        $this->assertSame(20000, $o->fresh()->totalPaisa());

        $two = $this->box($customer, $kitchen, ['plates' => 2, 'food_paisa' => 40000, 'meal_slot' => MealSlot::Dinner]);
        $this->assertSame(40000, $two->totalPaisa());

        $this->assertSame(['paisa' => 20000, 'estimate' => false], CustomerPrice::forCustomer(25000, $customer, BookingPlanner::today(), MealSlot::Lunch));
        $this->assertNull(CustomerPrice::limitFor($customer->forceFill(['max_price_paisa' => 15000]), $kitchen)); // never asked about a cook's price

        // the bill carries the same ৳200 a plate
        $customer->forceFill(['billing' => 'monthly'])->save();
        foreach ([$o, $two] as $b) {
            $b->forceFill(['status' => OrderStatus::Delivered])->save();
        }
        $bill = app(Billing::class)->issue($customer->fresh(), null, BookingPlanner::today(), notify: false);
        $this->assertSame(60000, (int) $bill->total_paisa);
    }

    public function test_switching_a_customer_moves_their_open_boxes_but_not_paid_ones(): void
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id, 'price_mode' => 'dynamic']);
        $open = $this->box($customer, $kitchen);
        $paid = $this->box($customer, $kitchen, ['meal_slot' => MealSlot::Dinner]);
        $paid->forceFill(['paid_at' => now()])->save();
        $this->assertSame(27400, $open->totalPaisa());

        $customer->update(['price_mode' => 'flat', 'flat_price_paisa' => 18000]);
        $this->assertSame(18000, $open->fresh()->totalPaisa());
        $this->assertSame(27400, $paid->fresh()->totalPaisa());

        $customer->update(['price_mode' => 'dynamic']);
        $this->assertSame(27400, $open->fresh()->totalPaisa());
    }

    public function test_a_flat_pay_cook_gets_exactly_her_amount_and_one_naming_her_price_as_before(): void
    {
        $kitchen = Kitchen::factory()->approved()->create(['cook_pay_paisa' => 12000, 'sets_price' => false]);
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id, 'price_mode' => 'dynamic']);

        $o = $this->box($customer, $kitchen, ['plates' => 2, 'food_paisa' => 40000]);
        $this->assertSame(24000, MoneyControl::cookGets($o));   // ৳120 × 2, nothing off
        $this->assertSame(0, (int) $o->box_cook_paisa);
        $this->assertSame(16000, (int) $o->platform_fee_paisa);
        $this->assertSame(['flat' => 12000], array_intersect_key(app(CookFees::class)->forApp($kitchen), ['flat' => 1]));

        // she starts naming her price: today's unsettled box goes back to the old sums
        $kitchen->update(['sets_price' => true]);
        $o->refresh();
        $this->assertSame(40000 - 3000 - 1200, MoneyControl::cookGets($o)); // ৳15 fee and ৳6 box share a plate
        $this->assertNull(app(CookFees::class)->forApp($kitchen->fresh())['flat']);

        // and back to flat at a new amount
        $kitchen->update(['sets_price' => false, 'cook_pay_paisa' => 13000]);
        $this->assertSame(26000, MoneyControl::cookGets($o->fresh()));

        // the customer's price is untouched by what the cook gets
        $this->assertSame(40000 + 6500 + 1800, $o->fresh()->totalPaisa());
    }

    public function test_area_manager_salary_or_per_parcel_per_person(): void
    {
        AppSetting::put(ShahidarPay::KEY, ['type' => 'fixed', 'value' => 2500]);
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id]);
        $salary = User::factory()->create(['am_pay' => 'salary']);
        $parcel = User::factory()->create(['am_pay' => 'parcel']);

        $a = $this->box($customer, $kitchen, ['shahidar_id' => $salary->id]);
        $b = $this->box($customer, $kitchen, ['shahidar_id' => $parcel->id, 'meal_slot' => MealSlot::Dinner]);
        foreach ([$a, $b] as $o) {
            $o->forceFill(['status' => OrderStatus::Delivered])->save();
        }
        $this->assertSame(0, (int) $a->fresh()->shahidar_fee_paisa);
        $this->assertSame(2500, (int) $b->fresh()->shahidar_fee_paisa);
        $this->assertSame('মাসিক বেতন (বক্সপ্রতি আলাদা আয় নেই)', ShahidarPay::text($salary));
        $this->assertStringContainsString('প্রতি পার্সেলে', ShahidarPay::text($parcel));
    }

    public function test_go_live_moves_todays_open_boxes(): void
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id]);
        $o = $this->box($customer, $kitchen);
        $this->assertSame(27400, $o->totalPaisa());

        Customer::query()->update(['price_mode' => 'flat', 'flat_price_paisa' => 20000]);
        Kitchen::query()->update(['cook_pay_paisa' => 12000, 'sets_price' => false]);
        PayModes::refreshAll();
        $o->refresh();
        $this->assertSame(20000, $o->totalPaisa());
        $this->assertSame(12000, MoneyControl::cookGets($o));
    }

    public function test_todays_boxes_paid_at_the_old_price_come_to_the_flat_price_with_the_overpay_owed_back(): void
    {
        $kitchen = Kitchen::factory()->approved()->create();
        $customer = Customer::factory()->create(['area_id' => $kitchen->area_id, 'price_mode' => 'dynamic']);
        $o = $this->box($customer, $kitchen);
        $o->forceFill(['status' => OrderStatus::Delivered, 'paid_at' => now()])->save();
        $this->assertSame(27400, $o->totalPaisa());

        $customer->update(['price_mode' => 'flat', 'flat_price_paisa' => 20000]);
        $this->assertSame(27400, $o->fresh()->totalPaisa()); // paid: left alone by the switch

        $this->assertSame(1, PayModes::squarePaid(BookingPlanner::today(), User::factory()->admin()->create()));
        $this->assertSame(20000, $o->fresh()->totalPaisa());
        $adj = MoneyAdjustment::where('party', 'customer')->where('party_id', $customer->id)->sole();
        $this->assertSame(7400, (int) $adj->amount_paisa); // ৳৭৪ owed back to her
        $this->assertSame(0, PayModes::squarePaid(BookingPlanner::today(), User::factory()->admin()->create())); // once
    }
}
