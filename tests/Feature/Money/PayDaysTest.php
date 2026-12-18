<?php

namespace Tests\Feature\Money;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\CxIssue;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Money\CashHandovers;
use App\Services\Orders\Billing;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F219 (owner, 18 Dec): money moves only on each person's own day. */
class PayDaysTest extends TestCase
{
    use RefreshDatabase;

    private User $am;

    private Kitchen $kitchen;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-05 09:00', 'Asia/Dhaka')); // a Thursday
        $this->am = User::factory()->create();
        $this->am->assignRole(Roles::SHAHIDAR);
        $this->kitchen = Kitchen::factory()->approved()->create();
        $this->customer = Customer::factory()->create(['billing' => 'weekly', 'pay_weekday' => 4]); // Thursday
        Pairing::create(['customer_id' => $this->customer->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $this->am->id, 'started_at' => now()]);
    }

    private function box(string $date): Order
    {
        static $seq = 0;

        return Order::create([
            'service_date' => $date, 'seq' => ++$seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $this->kitchen->id,
            'customer_id' => $this->customer->id, 'shahidar_id' => $this->am->id, 'plates' => 1, 'food_paisa' => 15000,
            'delivery_fee_paisa' => 2000, 'status' => OrderStatus::Delivered,
        ]);
    }

    public function test_a_weekly_customer_is_billed_on_their_own_weekday_and_the_delivery_man_takes_it_that_day(): void
    {
        $this->box('2026-11-03');
        $this->box('2026-11-05'); // today: next week's bill

        $bills = app(Billing::class)->issueDue();
        $this->assertCount(1, $bills);
        $bill = $bills->first()->fresh();
        $this->assertSame('2026-11-05', $bill->collect_on->toDateString());
        $this->assertSame(1, $bill->orders_count);

        $list = $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertOk()->json('data.bills');
        $this->assertSame($bill->id, $list[0]['id']);
        $this->assertSame(17000, $list[0]['due_paisa']);

        $this->postJson("/api/v1/shahidar/bills/{$bill->id}/collected")->assertOk();
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame(17000, CashHandovers::held($this->am)); // his cash until he hands it over
        $this->assertSame([], $this->getJson('/api/v1/shahidar/today')->json('data.bills'));
    }

    public function test_not_on_another_day_and_overdue_goes_to_customer_experience(): void
    {
        $this->box('2026-11-03');
        $bill = app(Billing::class)->issueDue()->first();

        $this->travelTo(Carbon::parse('2026-11-06 09:00', 'Asia/Dhaka')); // Friday
        $this->assertSame([], $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/today')->json('data.bills'));
        $this->postJson("/api/v1/shahidar/bills/{$bill->id}/collected")->assertUnprocessable();
        $this->assertSame([], app(Billing::class)->issueDue()->all()); // Friday is not their day

        $this->assertSame(1, app(Billing::class)->raiseOverdue());
        $this->assertSame(1, CxIssue::where('kind', 'bill_due')->where('customer_id', $this->customer->id)->count());
        $this->assertSame(0, app(Billing::class)->raiseOverdue()); // once

        app(Billing::class)->collectTomorrow($bill->fresh());
        $this->travelTo(Carbon::parse('2026-11-07 09:00', 'Asia/Dhaka'));
        $this->assertCount(1, $this->getJson('/api/v1/shahidar/today')->json('data.bills'));
    }

    public function test_monthly_customers_default_to_the_first_and_cooks_can_take_money_monthly(): void
    {
        $c = Customer::factory()->create(['billing' => 'monthly']);
        $this->assertTrue($c->billDayOn(Carbon::parse('2026-12-01', 'Asia/Dhaka')));
        $this->assertFalse($c->billDayOn(Carbon::parse('2026-12-02', 'Asia/Dhaka')));
        $this->assertSame('প্রতি মাসের ১ তারিখ', $c->payDayLabel());

        $this->kitchen->update(['pay_cycle' => 'monthly', 'pay_monthday' => 10]);
        $this->assertTrue($this->kitchen->paidOn(Carbon::parse('2026-11-10', 'Asia/Dhaka')));
        $this->assertFalse($this->kitchen->paidOn(Carbon::parse('2026-11-11', 'Asia/Dhaka')));
        $this->assertSame('2026-11-10', $this->kitchen->nextPayDay()->toDateString());
    }

    public function test_a_cook_says_she_got_a_box_s_money_only_on_her_day(): void
    {
        $this->kitchen->update(['pay_cycle' => 'weekly', 'pay_weekday' => 0]); // Sunday
        $o = $this->box('2026-11-04');
        $this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/money')->assertOk()->assertJsonPath('data.pay.today', false);
        $this->postJson("/api/v1/my/money/{$o->id}/received")->assertUnprocessable();

        $this->travelTo(Carbon::parse('2026-11-08 09:00', 'Asia/Dhaka')); // Sunday
        $this->postJson("/api/v1/my/money/{$o->id}/received")->assertOk();
    }
}
