<?php

namespace Tests\Feature\Money;

use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\Offers;
use App\Services\Orders\Billing;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F218 (owner, 18 Dec: "সব জায়গায় চেক দাও"): one box with everything on it — food, delivery,
 * the food box's price and an offer — and every screen that shows its money must agree.
 */
class PriceSanityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $am;

    private Customer $customer;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]);
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]); // customer ৳৯, cook ৳৬
        $this->admin = User::factory()->admin()->create();
        $this->am = User::factory()->role(Roles::SHAHIDAR)->create();
        $this->customer = Customer::factory()->create();
        $this->kitchen = Kitchen::factory()->approved()->create();
    }

    private function box(string $slot, string $status, int $day = 0): Order
    {
        $o = Order::create([
            'customer_id' => $this->customer->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $this->am->id, 'status' => OrderStatus::Booked,
            'service_date' => now('Asia/Dhaka')->addDays($day)->toDateString(), 'seq' => (int) Order::max('seq') + 1, 'meal_slot' => $slot, 'plates' => 1,
            'food_paisa' => 15000, 'delivery_fee_paisa' => 10000, 'payment_method' => 'cash', 'title' => 'ভাত, ডাল',
        ]);
        $offer = Offer::firstOrCreate(['name' => 'ডেলিভারি ফ্রি'], ['food_pct' => 0, 'delivery_pct' => 100, 'cook_fee_pct' => 100]);
        $o = app(Offers::class)->apply($o, $offer, $this->admin);
        $o->forceFill(['status' => $status])->save();

        return $o->fresh();
    }

    public function test_every_screen_agrees_on_one_box(): void
    {
        $o = $this->box('lunch', 'picked_up');
        // food ৳১৫০ + delivery ৳১০০ − offer ৳১০০ + box ৳৯ = ৳১৫৯; before the offer ৳২৫৯
        $this->assertSame(900, (int) $o->box_customer_paisa);
        $this->assertSame(600, (int) $o->box_cook_paisa);
        $this->assertSame(15900, $o->totalPaisa());
        $tag = ['total_paisa' => 15900, 'full_paisa' => 25900, 'offer_paisa' => 10000];
        $this->assertSame($tag, array_intersect_key($o->priceTag(), $tag)); // F253 adds the loyalty part beside it
        $pick = fn (array $row) => array_intersect_key($row, $tag);

        // customer: today
        $today = $this->actingAs($this->customer->user, 'sanctum')->getJson('/api/v1/my/meals')->assertOk()->json('data.today');
        $this->assertSame($tag, $pick(collect($today)->firstWhere('id', $o->id)));
        // customer: booking page
        $reg = $this->getJson('/api/v1/regular')->assertOk()->json();
        $row = collect(data_get($reg, 'data.orders') ?? data_get($reg, 'data.today') ?? [])->firstWhere('id', $o->id);
        $this->assertNotNull($row, 'booking page row');
        $this->assertSame($tag, $pick($row));

        // delivery man: today
        $am = $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/today')->assertOk()->json('data.orders');
        $this->assertSame($tag, $pick(collect($am)->firstWhere('id', $o->id)));

        // delivered and paid to the delivery man
        $o->forceFill(['status' => OrderStatus::Delivered, 'paid_at' => now(), 'collected_by' => $this->am->id])->save();

        // customer: money
        $due = $this->actingAs($this->customer->user, 'sanctum')->getJson('/api/v1/my/meals/money')->assertOk()->json('data.due.rows.0');
        $this->assertSame([15900, 25900, 10000], [$due['amount_paisa'], $due['full_paisa'], $due['offer_paisa']]);
        // customer: history
        $h = collect($this->getJson('/api/v1/my/history')->assertOk()->json('data'))->firstWhere('id', $o->id);
        $this->assertNotNull($h, 'history row');
        $this->assertSame($tag, $pick($h));

        // delivery man: hand cash
        $cash = $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/cash')->assertOk()->json('data');
        $c = collect($cash['collected'] ?? [])->firstWhere('order_id', $o->id);
        $this->assertSame([15900, 25900, 10000], [$c['amount_paisa'], $c['full_paisa'], $c['offer_paisa']]);

        // cook: her money = food − fee (let off) − her delivery cut − her box share
        $cook = $this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/money')->assertOk()->json('data.due.rows.0');
        $this->assertSame(600, $cook['box_paisa']);
        $this->assertSame(1500, $cook['cook_offer_paisa']);
        $this->assertSame(15000 - $cook['fee_paisa'] - 600, $cook['amount_paisa']);

        // the bill: its total is what the boxes cost
        $this->customer->forceFill(['billing' => 'weekly'])->save();
        $o->forceFill(['paid_at' => null, 'collected_by' => null])->save();
        $bill = app(Billing::class)->issue($this->customer->fresh(), $this->admin, null, false);
        $this->assertSame(15900, (int) $bill->total_paisa);
        $this->get('/bill/'.$bill->token)->assertOk()->assertSee('৳১৫৯')->assertSee('৳২৫৯');
    }
}
