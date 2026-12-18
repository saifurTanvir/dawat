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
use App\Services\Money\CookLedger;
use App\Services\Money\DeliveryFees;
use App\Services\Money\MealCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F215 regression (owner, 18 Dec: "সব জায়গায় বক্সের দাম"): every place that tells a cook what she
 * gets, or a customer what a plate costs, counts the food box — and a guard so new code can't forget it.
 */
class BoxShareEverywhereTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]); // cook ৳৬, customer ৳৯ a plate
    }

    public function test_cook_screens_show_her_box_share(): void
    {
        $k = Kitchen::factory()->approved()->create();
        $b = app(CookFees::class)->breakdown($k, 16000);
        $this->assertSame(600, $b['box']);

        // the menu form ("এখন") and every other form that works out "আপনি পাবেন" as she types
        $this->assertSame(600, app(CookDay::class)->page($k)['fees']['box']['value']);
        $this->assertSame(600, app(CookFees::class)->forApp($k)['box']['value']);
        // "দাম হিসাব" (the price calculator)
        $q = app(MealCalculator::class)->quote($k, [], null, 16000);
        $this->assertSame(600, $q['mine']['box_paisa']);
        $this->assertSame(16000 - $q['mine']['fee_paisa'] - 600, $q['mine']['cook_paisa']);
        $this->assertSame(16000 + DeliveryFees::rule($k->area)['paisa'] + 900, $q['mine']['customer_paisa']);
        // the share helper
        $this->assertSame(['fee_paisa' => $b['platform'] + $b['delivery'], 'box_paisa' => 600, 'cook_paisa' => $b['cook']], CookDay::share($k, 16000));
    }

    public function test_her_money_page_shows_the_box_line_and_takes_it_off(): void
    {
        $k = Kitchen::factory()->approved()->create();
        $o = Order::create([
            'service_date' => now()->toDateString(), 'seq' => 1, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $k->id,
            'customer_id' => Customer::factory()->create()->id, 'food_paisa' => 16000, 'plates' => 1, 'delivery_fee_paisa' => 2000,
            'status' => OrderStatus::Delivered, 'payment_method' => 'cash',
        ]);
        $row = collect(app(CookLedger::class)->due($k)['rows'])->firstWhere('order_id', $o->id);
        $this->assertSame((int) $o->fresh()->box_cook_paisa, $row['box_paisa']);
        $this->assertGreaterThan(0, $row['box_paisa']);
        $this->assertSame(16000 - $row['fee_paisa'] - $row['box_paisa'], $row['amount_paisa']);
    }

    /** New code that works out a cook's money or a customer's plate price must count the box too. */
    public function test_guard_no_money_code_forgets_the_box(): void
    {
        $skip = [
            'app/Services/Money/CookFees.php',          // makes the breakdown itself ($b['box'])
            'app/Services/Admin/DashboardData.php',     // Dawat's own income line, not the cook's or customer's money
            'app/Services/Delivery/HomeTrips.php',      // the delivery fare alone
            'app/Services/Delivery/OfficeTrips.php',    // the delivery fare alone
        ];
        $missing = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'))) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace(base_path().'/', '', $f->getPathname());
            $src = file_get_contents($f->getPathname());
            if (in_array($rel, $skip, true)) {
                continue;
            }
            if (str_contains($src, 'cook_delivery_paisa') && ! str_contains($src, 'box_cook_paisa')) {
                $missing[] = $rel.' (cook money without box_cook_paisa)';
            }
            if (preg_match('/deliveryFor\(|TripFare::perPlate\(/', $src) && ! preg_match('/BoxCost|box_customer_paisa/', $src)) {
                $missing[] = $rel.' (customer plate price without the box)';
            }
            if (preg_match("/\['platform'\]\s*\+\s*\\\$b\['delivery'\]/", $src) && ! str_contains($src, "['box']")) {
                $missing[] = $rel.' (fee lines without the box line)';
            }
        }
        $this->assertSame([], $missing);
    }
}
