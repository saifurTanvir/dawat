<?php

namespace Tests\Feature;

use App\Filament\Resources\PriceGuides\Pages\ManagePriceGuides;
use App\Models\AppSetting;
use App\Models\BotFact;
use App\Models\Kitchen;
use App\Models\PriceGuide;
use App\Models\User;
use App\Services\Money\CookFees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** F145 (owner, 3 Dec): cooks see which meal might sell for how much; admins keep the list. */
class PriceGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_seeds_the_list_and_the_bot_knows_it(): void
    {
        $this->assertSame(20, PriceGuide::count());
        $fact = BotFact::where('topic', PriceGuide::BOT_TOPIC)->first();
        $this->assertNotNull($fact);
        $this->assertStringContainsString('৯৫ টাকা', $fact->body);
    }

    public function test_a_cook_gets_the_active_list_with_her_fee_rules(): void
    {
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500, 'delivery_cut_type' => 'fixed', 'delivery_cut_value' => 0]);
        PriceGuide::query()->delete();
        PriceGuide::create(['title' => 'ভাত, মুরগি', 'price_paisa' => 15000]);
        PriceGuide::create(['title' => 'লুকানো', 'price_paisa' => 9000, 'is_active' => false]);
        $kitchen = Kitchen::factory()->create();
        Sanctum::actingAs($kitchen->user);

        $this->getJson('/api/v1/price-guide')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'ভাত, মুরগি')
            ->assertJsonPath('data.0.price_paisa', 15000)
            ->assertJsonPath('fees.platform.value', 1500);
    }

    public function test_an_admin_changes_a_price_and_the_bot_follows(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $item = PriceGuide::where('title', 'মঙ্গোলিয়ান চিকেন, ফ্রাইড রাইস')->firstOrFail();

        Livewire::test(ManagePriceGuides::class)
            ->callTableAction('edit', $item, ['title' => $item->title, 'price_taka' => 175, 'sort_order' => 1, 'is_active' => true])
            ->assertHasNoTableActionErrors();

        $this->assertSame(17500, $item->fresh()->price_paisa);
        $this->assertStringContainsString('১৭৫ টাকা: মঙ্গোলিয়ান চিকেন', BotFact::where('topic', PriceGuide::BOT_TOPIC)->value('body'));
    }
}
