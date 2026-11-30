<?php

namespace Tests\Feature\Money;

use App\Models\AppSetting;
use App\Models\Area;
use App\Models\BotFact;
use App\Services\Money\CookFees;
use App\Services\Money\CustomerPrice;
use App\Services\Money\PriceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F121: the final pricing — cook ৳15, customer one price with ৳25 delivery inside, rider ৳25. */
class OnePriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_are_the_owners_final_numbers(): void
    {
        $fees = AppSetting::get(CookFees::KEY);
        $this->assertSame(['fixed', 1500, 'fixed', 0], [$fees['platform_fee_type'], $fees['platform_fee_value'], $fees['delivery_cut_type'], $fees['delivery_cut_value']]);
        $this->assertSame(0, Area::where('delivery_fee_paisa', '!=', 2500)->count());
        $this->assertGreaterThan(0, Area::count());
        $this->assertSame(25, config('dawat.shahidar.income.per_parcel'));
        $this->assertSame('চূড়ান্ত: গৃহিণী ১৫, কাস্টমার ২৫', AppSetting::get(PriceCalculator::KEY)['plans'][0]['name']);
    }

    public function test_customer_price_and_limits(): void
    {
        $area = Area::factory()->make(['delivery_fee_paisa' => 2500]);

        $this->assertSame(14500, CustomerPrice::plate(12000, $area));
        $this->assertSame(15500, CustomerPrice::cookCeiling(18000, $area));
        $this->assertNull(CustomerPrice::cookCeiling(null, $area));
        $this->assertSame(12000, CustomerPrice::plate(12000, null));
    }

    public function test_bot_knows_the_new_pricing_and_keeps_the_split_from_customers(): void
    {
        $cook = BotFact::where('audience', 'cook')->where('topic', 'উনি কত পান')->value('body');
        $this->assertStringContainsString('১০০ টাকা হলে ৮৫ টাকা', $cook);
        $this->assertStringNotContainsString('গ্রাহক আলাদা দেন', $cook);

        $customer = BotFact::where('audience', 'customer')->where('topic', 'খাবারের দাম (গ্রাহকের জন্য)')->value('body');
        $this->assertStringContainsString('আলাদা কোনো ডেলিভারি চার্জ নেই', $customer);
        $this->assertStringContainsString('গ্রাহককে বলবেন না', $customer);
        $this->assertStringNotContainsString('ডেলিভারি ২৫', $customer);
        $this->assertStringNotContainsString('ডেলিভারিসহ', BotFact::where('topic', 'অফিসে প্রথম লাঞ্চ (ট্রায়াল)')->value('body'));
        $this->assertStringContainsString('৬ ডিসেম্বর', BotFact::where('topic', 'অফিসে প্রথম লাঞ্চ (ট্রায়াল)')->value('body'));

        $this->assertStringContainsString('প্রতিটা পার্সেলে ২৫ টাকা', BotFact::where('audience', 'shahidar')->where('topic', 'এলাকা ম্যানেজার (ডেলিভারি) হতে চাইলে')->value('body'));
        $this->assertStringContainsString('দাওয়াতের ফি ১৫ টাকা বাদে', BotFact::where('topic', 'গৃহিণী টাকা কখন আর কীভাবে পান, খালি বক্স কীভাবে ফেরত আসে')->value('body'));
    }
}
