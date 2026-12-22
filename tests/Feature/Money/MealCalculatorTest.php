<?php

namespace Tests\Feature\Money;

use App\Filament\Pages\MealCalculatorPage;
use App\Filament\Pages\PriceCalculatorPage;
use App\Filament\Resources\MealDishes\Pages\ManageMealDishes;
use App\Filament\Resources\MealIngredients\Pages\ManageMealIngredients;
use App\Models\AppSetting;
use App\Models\BotFact;
use App\Models\Kitchen;
use App\Models\MealDish;
use App\Models\MealIngredient;
use App\Models\Order;
use App\Models\PriceGuide;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\DeliveryFees;
use App\Services\Money\MealCalculator;
use App\Support\AdminFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** F175 (owner, 8 Dec): build a plate, see its cost at market prices, a fair price and what the cook keeps. */
class MealCalculatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        AppSetting::put(DeliveryFees::KEY, ['global' => 2500]);
    }

    private function dish(string $name): MealDish
    {
        return MealDish::where('name', $name)->firstOrFail();
    }

    /** Paijam rice, two pieces of broiler, potato bhorta, thin dal. */
    private function broilerPlate(): array
    {
        return [
            $this->dish('ভাত (পাইজাম চাল)')->id,
            $this->dish('ব্রয়লার তরকারি / ঝাল (২ পিস)')->id,
            $this->dish('আলু ভর্তা')->id,
            $this->dish('পাতলা ডাল')->id,
        ];
    }

    public function test_seeded_market_prices_give_the_owners_numbers(): void
    {
        // 150 g paijam at ৳62.5/kg.
        $this->assertEqualsWithDelta(937.5, $this->dish('ভাত (পাইজাম চাল)')->costPaisa(null), 0.01);
        // 180 g dressed broiler from ৳170/kg live at 70%, 20 ml loose soybean, ৳9 masala.
        $oil = MealIngredient::where('name', 'সয়াবিন তেল (খোলা)')->firstOrFail();
        $this->assertEqualsWithDelta(17000 * 0.18 / 0.7 + 18800 * 0.02 + 900, $this->dish('ব্রয়লার তরকারি / ঝাল (২ পিস)')->costPaisa($oil), 0.01);

        $q = app(MealCalculator::class)->quote(null, $this->broilerPlate());
        $this->assertSame(4, count($q['lines']));
        $this->assertSame(8660, $q['cost_paisa']); // with ৳4 gas
        // ৳86.6 + ৳30 work → the lowest round price that leaves that after Dawat's ৳15.
        $this->assertSame(14000, $q['suggested']['price_paisa']);
        $this->assertSame(1500, $q['suggested']['fee_paisa']);
        $this->assertSame(12500, $q['suggested']['cook_paisa']);
        $this->assertSame(3840, $q['suggested']['keep_paisa']);
        $this->assertSame(16500, $q['suggested']['customer_paisa']);
        $this->assertNull($q['mine']);
    }

    public function test_a_cook_builds_a_plate_in_the_app_with_her_own_fee_and_price(): void
    {
        $kitchen = Kitchen::factory()->create();
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'percent', 'platform_fee_value' => 1000, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        Sanctum::actingAs($kitchen->user);

        $catalog = $this->getJson('/api/v1/my/meal-calculator')->assertOk()->json('data');
        $this->assertSame(['rice', 'main', 'side', 'bhorta', 'dal', 'extra'], array_column($catalog['sections'], 'key'));
        $main = collect($catalog['sections'])->firstWhere('key', 'main');
        $this->assertSame(['মুরগি', 'মাছ', 'মাংস', 'ডিম'], array_column($main['groups'], 'name'));
        $this->assertCount(3, $catalog['oils']);

        $mustard = MealIngredient::where('name', 'সরিষার তেল')->value('id');
        $q = $this->postJson('/api/v1/my/meal-calculator/quote', ['dish_ids' => $this->broilerPlate(), 'oil_id' => $mustard, 'price_taka' => 120])
            ->assertOk()->json('data');

        $this->assertSame('সরিষার তেল', $q['oil']['name']);
        // A 10% fee: at ৳120 she gets ৳108; the market costs more than with soybean oil.
        $this->assertSame(12000, $q['mine']['price_paisa']);
        $this->assertSame(10800, $q['mine']['cook_paisa']);
        $this->assertSame(10800 - $q['cost_paisa'], $q['mine']['keep_paisa']);
        $this->assertGreaterThan(8660, $q['cost_paisa']);
        // The fair price still leaves ৳30 after a percent fee.
        $this->assertGreaterThanOrEqual($q['cost_paisa'] + 3000, $q['suggested']['cook_paisa']);

        $this->postJson('/api/v1/my/meal-calculator/quote', ['dish_ids' => []])->assertOk()->assertJsonPath('data.cost_paisa', 0);
    }

    public function test_changing_a_market_price_or_the_rules_in_the_panel_moves_every_plate(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $before = app(MealCalculator::class)->quote(null, $this->broilerPlate());

        $broiler = MealIngredient::where('name', 'ব্রয়লার মুরগি (জীবিত)')->firstOrFail();
        Livewire::test(ManageMealIngredients::class)
            ->callTableAction('edit', $broiler, ['name' => $broiler->name, 'kind' => 'other', 'price_taka' => 240, 'unit' => 'kg', 'sort_order' => 1, 'is_active' => true])
            ->assertHasNoTableActionErrors();
        $this->assertSame(24000, $broiler->fresh()->price_paisa);

        $after = app(MealCalculator::class)->quote(null, $this->broilerPlate());
        $this->assertEqualsWithDelta(7000 * 0.18 / 0.7, $after['cost_paisa'] - $before['cost_paisa'], 1);

        Livewire::test(ManageMealDishes::class)
            ->callAction('create', ['section' => 'main', 'group' => 'মাছ', 'name' => 'ইলিশ ভাজা', 'meal_ingredient_id' => $broiler->id, 'quantity' => 80, 'yield_percent' => 100, 'oil_ml' => 15, 'other_taka' => 4, 'sort_order' => 99, 'is_active' => true])
            ->assertHasNoActionErrors();
        $this->assertSame(400, MealDish::where('name', 'ইলিশ ভাজা')->value('other_paisa'));

        Livewire::test(MealCalculatorPage::class)
            ->set('settings.profit_taka', 40)
            ->set('settings.gas_taka', 5)
            ->call('saveSettings');
        $this->assertSame(4000, app(MealCalculator::class)->settings()['profit_paisa']);
        $this->assertSame(500, app(MealCalculator::class)->settings()['gas_paisa']);
    }

    public function test_admin_page_shows_the_plate_and_the_bot_knows_the_tab(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/prices/meal-calculator')->assertOk()->assertSee('খাবারের দাম হিসাব');
        $this->get('/admin/prices/meal-ingredients')->assertOk()->assertSee('ব্রয়লার মুরগি (জীবিত)');
        $this->get('/admin/prices/meal-dishes')->assertOk()->assertSee('ভাত (পাইজাম চাল)');

        Livewire::test(MealCalculatorPage::class)
            ->set('plate.dish_ids', $this->broilerPlate())
            ->assertSee('প্রস্তাবিত দাম')
            ->assertSee('৳১৪০');

        $this->assertStringContainsString('"দাম হিসাব"', BotFact::where('topic', 'দাম হিসাব (ক্যালকুলেটর)')->value('body'));
    }

    /** Owner (22 Dec): one "খাবারের দাম" menu with tabs; the cooks' price list made of dishes follows market prices. */
    public function test_price_list_rows_made_of_dishes_follow_the_market(): void
    {
        $plate = $this->broilerPlate();
        $guide = PriceGuide::create(['title' => 'ভাত, ব্রয়লার, ডাল', 'price_paisa' => 0, 'dish_ids' => $plate]);
        $first = app(MealCalculator::class)->quote(null, $plate)['suggested']['price_paisa'];
        $this->assertSame($first, $guide->fresh()->price_paisa);
        $this->assertStringContainsString(Order::banglaDigits((string) intdiv($first, 100)), BotFact::where('topic', PriceGuide::BOT_TOPIC)->value('body'));

        $chicken = MealIngredient::where('name', 'like', 'ব্রয়লার%')->firstOrFail();
        $chicken->update(['price_paisa' => $chicken->price_paisa * 2]); // the market moves
        $this->assertGreaterThan($first, $guide->fresh()->price_paisa);

        $typed = PriceGuide::create(['title' => 'হাতে লেখা', 'price_paisa' => 15000]);
        $chicken->update(['price_paisa' => 1]);
        $this->assertSame(15000, $typed->fresh()->price_paisa); // a typed price stays as typed
    }

    public function test_one_menu_with_tabs_and_the_fee_planner_for_admins_only(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/prices/price-guides')->assertOk()->assertSee('বাজারদর')->assertSee('ক্যালকুলেটর')->assertSee('খাবার ও উপকরণ');
        $this->get('/admin/price-calculator')->assertOk();
        $this->assertSame('অ্যাডমিনের সহায়ক', PriceCalculatorPage::getNavigationGroup());
        $this->assertContains(PriceCalculatorPage::class, AdminFeatures::ADMIN_ONLY);
    }
}
