<?php

namespace Tests\Feature\Money;

use App\Filament\Pages\PriceCalculatorPage;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\PriceCalculator;
use App\Support\AdminFeatures;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PriceCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function plan(string $name): array
    {
        $result = app(PriceCalculator::class)->calculate(PriceCalculator::defaults());

        return collect($result['plans'])->firstWhere('name', $name);
    }

    public function test_the_owners_120_taka_example_on_the_percent_plan(): void
    {
        $row = collect($this->plan('% মডেল: গৃহিণী ১০%, কাস্টমার +৩০')['rows'])->firstWhere('food', 12000);

        $this->assertSame([15000.0, 10800, 2500.0, 1700.0], [(float) $row['customer'], (int) $row['cook_gets'], (float) $row['rider'], (float) $row['dawat']]);
        // VAT inside ৳17 at 15%, 1.5% of ৳150, the sticker, then 10% of what is left.
        $this->assertEqualsWithDelta(221.74, $row['items'][0]['amount'], 0.01);
        $this->assertEqualsWithDelta(225.0, $row['items'][1]['amount'], 0.01);
        $this->assertEqualsWithDelta(1122.53, $row['net'], 0.01);
    }

    public function test_an_odd_price_is_rounded_up_and_the_extra_is_dawats(): void
    {
        $row = collect($this->plan('% মডেল: গৃহিণী ১০%, কাস্টমার +৩০')['rows'])->firstWhere('food', 10500);

        $this->assertEquals(14000, $row['customer']);
        $this->assertEquals(500, $row['rounding']);
        $this->assertEquals(1050 + 3500 - 2500, $row['dawat']);
    }

    public function test_flat_plans_and_a_new_fixed_item(): void
    {
        $s = PriceCalculator::defaults();
        $s['items'][] = ['name' => 'বক্স', 'type' => 'fixed', 'value' => 800, 'base' => 'dawat', 'inclusive' => false];
        $plan = collect(app(PriceCalculator::class)->calculate($s)['plans'])->firstWhere('name', 'চূড়ান্ত: গৃহিণী ১৫, কাস্টমার ২৫');
        $row = collect($plan['rows'])->firstWhere('food', 12000);

        $this->assertEquals([14500, 10500, 1500], [$row['customer'], $row['cook_gets'], $row['dawat']]);
        $this->assertSame('বক্স', $row['items'][4]['name']);
        $this->assertEquals(800, $row['items'][4]['amount']);
        // ৳15 − VAT − gateway − sticker − 10% risk − ৳8 box.
        $this->assertEqualsWithDelta((1500 - 195.65 - 217.5 - 6) * 0.9 - 800, $row['net'], 0.05);

        // F121's running costs (৳8,975 a month, 22 days): the final plan pays them at about 42 plates a day;
        // ৳30 in all on a ৳25 rider leaves Dawat almost nothing.
        $plans = collect(app(PriceCalculator::class)->calculate(PriceCalculator::defaults())['plans']);
        $final = $plans->firstWhere('name', 'চূড়ান্ত: গৃহিণী ১৫, কাস্টমার ২৫');
        $this->assertEqualsWithDelta(42, $final['breakeven_per_day'], 1);
        $this->assertGreaterThan(0, $final['monthly_profit']);
        $thin = $plans->firstWhere('name', 'ফ্ল্যাট: গৃহিণী ১৫, কাস্টমার ১৫');
        $this->assertGreaterThan(150, $thin['breakeven_per_day']);
        $this->assertLessThan(0, $thin['monthly_profit']);
    }

    public function test_admin_changes_numbers_sees_results_and_saves_without_touching_real_fees(): void
    {
        $before = AppSetting::get(CookFees::KEY);
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/price-calculator')->assertOk()->assertSee('দামের হিসাব')->assertSee('৳১৫০');

        $page = Livewire::test(PriceCalculatorPage::class)
            ->set('data.prices', ['২০০'])
            ->set('data.rider_value', 30)
            ->assertSee('৳২৩০'); // ৳200 + ৳30 on the percent plan
        $page->callAction('save')->assertHasNoActionErrors();

        $saved = AppSetting::get(PriceCalculator::KEY);
        $this->assertSame([20000], $saved['prices']);
        $this->assertSame(['type' => 'fixed', 'value' => 3000], $saved['rider']);
        $this->assertSame(1500, $saved['items'][0]['value']);
        $this->assertEquals($before, AppSetting::get(CookFees::KEY));

        $page->callAction('reset');
        $this->assertSame(PriceCalculator::defaults()['prices'], AppSetting::get(PriceCalculator::KEY)['prices']);
    }

    /** Owner (22 Dec): an admin's helper now — admins only. */
    public function test_it_is_for_admins_only(): void
    {
        $this->assertContains(PriceCalculatorPage::class, AdminFeatures::ADMIN_ONLY);

        $cook = User::factory()->create();
        $cook->assignRole(Roles::COOK);
        $this->assertFalse(AdminFeatures::allows(PriceCalculatorPage::class, $cook));
        $this->actingAs($cook)->get('/admin/price-calculator')->assertForbidden();
    }
}
