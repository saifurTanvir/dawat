<?php

namespace Tests\Feature\Regular;

use App\Enums\OrderStatus;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\Offers;
use App\Services\Orders\Billing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F217 (owner, 18 Dec): an offer shows wherever its box's price shows — the price before it struck
 * through, the price after, and how much is let off; for the cook, Dawat's fee let off.
 */
class OffersShownTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]);
        $this->admin = User::factory()->admin()->create();
    }

    private function offeredBox(string $status = 'delivered'): Order
    {
        $o = Order::create([
            'customer_id' => Customer::factory()->create()->id, 'kitchen_id' => Kitchen::factory()->approved()->create()->id, 'status' => OrderStatus::Booked,
            'service_date' => now('Asia/Dhaka')->toDateString(), 'seq' => (int) Order::max('seq') + 1, 'meal_slot' => 'lunch', 'plates' => 1,
            'food_paisa' => 15000, 'delivery_fee_paisa' => 10000, 'payment_method' => 'cash',
        ]);
        $offer = Offer::create(['name' => 'প্রথম সপ্তাহ', 'food_pct' => 0, 'delivery_pct' => 100, 'cook_fee_pct' => 100]);
        $o = app(Offers::class)->apply($o, $offer, $this->admin);
        $o->forceFill(['status' => $status])->save();

        return $o->fresh();
    }

    public function test_a_box_carries_its_price_before_the_offer(): void
    {
        $o = $this->offeredBox();
        $this->assertSame(['total_paisa' => 15000, 'full_paisa' => 25000, 'offer_paisa' => 10000], array_intersect_key($o->priceTag(), array_flip(['total_paisa', 'full_paisa', 'offer_paisa'])));
    }

    public function test_the_customer_sees_the_offer_on_their_money_page_and_bill(): void
    {
        $o = $this->offeredBox();
        $c = $o->customer;

        $due = $this->actingAs($c->user, 'sanctum')->getJson('/api/v1/my/meals/money')->assertOk()->json('data.due');
        $this->assertSame(15000, $due['rows'][0]['amount_paisa']);
        $this->assertSame(25000, $due['rows'][0]['full_paisa']);
        $this->assertSame(10000, $due['rows'][0]['offer_paisa']);
        $this->assertSame(10000, $due['offer_paisa']);

        $c->forceFill(['billing' => 'weekly'])->save();
        $bill = app(Billing::class)->issue($c->fresh(), $this->admin, null, false);
        $this->get('/bill/'.$bill->token)->assertOk()->assertSee('<s class="text-sm text-chili">৳২৫০</s>', false)->assertSee('অফারে মোট ছাড়');
    }

    public function test_the_cook_sees_dawats_fee_let_off(): void
    {
        $o = $this->offeredBox();
        $row = $this->actingAs($o->kitchen->user, 'sanctum')->getJson('/api/v1/my/money')->assertOk()->json('data.due.rows.0');
        $this->assertSame(1500, $row['cook_offer_paisa']);
        $this->assertSame(0, $row['fee_paisa'] - (int) $o->cook_delivery_paisa);
    }

    public function test_the_cook_and_customer_see_an_offer_given_for_some_days(): void
    {
        $offer = Offer::create(['name' => 'ফ্রি সপ্তাহ', 'food_pct' => 0, 'delivery_pct' => 0, 'cook_fee_pct' => 100]);
        $k = Kitchen::factory()->approved()->create();
        app(Offers::class)->grant($offer, $k, now('Asia/Dhaka')->toDateString(), 7, $this->admin);

        $this->assertStringContainsString('দাওয়াতের ফি মাফ', Offers::cookBanners($k)[0]);
        $this->actingAs($k->user, 'sanctum')->getJson('/api/v1/my/money')->assertJsonPath('data.offers.0', Offers::cookBanners($k)[0]);
    }

    /** The guard: a box's price never goes out without its offer (add priceTag() to new payloads). */
    public function test_no_payload_sends_a_box_price_without_its_offer(): void
    {
        $bad = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Filament/')) {
                continue;
            }
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if (preg_match("/'(total_paisa|amount_paisa|price_paisa)'\\s*=>\\s*(intdiv\\()?\\$\\w+(\\?)?->totalPaisa\\(\\)/", $line)
                    && ! str_contains(implode('', array_slice($lines, $i, 3)), 'full_paisa')
                    && ! str_contains($line, 'F217-ok')) {
                    $bad[] = str_replace(base_path().'/', '', $file->getPathname()).':'.($i + 1);
                }
            }
        }
        $this->assertSame([], $bad, 'A box price is sent without its offer — use $order->priceTag() (F217).');
    }
}
