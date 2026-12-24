<?php

namespace Tests\Feature\Money;

use App\Models\AppSetting;
use App\Models\MealDish;
use App\Models\Order;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\DeliveryFees;
use App\Services\Money\MealCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner (24 Dec): anyone can see how a plate's price is made — food price + 60% of the box + delivery. */
class PublicPriceCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_bill_adds_the_customers_box_share_and_delivery_to_the_food_price(): void
    {
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        AppSetting::put(DeliveryFees::KEY, ['global' => 3000]);
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $ids = MealDish::query()->active()->whereIn('section', ['rice', 'dal'])->limit(2)->pluck('id')->all();
        $food = app(MealCalculator::class)->quote(null, $ids)['suggested']['price_paisa'];
        $total = $food + 900 + 3000;

        $this->get('/calculator?d[]='.implode('&d[]=', $ids))->assertOk()
            ->assertSee('গৃহিণীর পরিশ্রম ও দাওয়াতের সেবা')->assertSee('৳৯')->assertSee('৳৩০')->assertSee('৬০%')
            ->assertSee('৳'.Order::banglaDigits(number_format($total / 100)));
        $this->get('/calculator?d[]=0')->assertOk()->assertSee('অন্তত একটা খাবার');
        $this->get('/dam')->assertRedirect('/calculator');
    }
}
