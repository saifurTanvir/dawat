<?php

namespace Tests\Feature\Kitchen;

use App\Models\AppSetting;
use App\Models\Area;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Post;
use App\Models\User;
use App\Services\Money\FixedPlatePrice;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** Owner (30 Dec): cooks send only the dish; the plate is ৳200 (Dawat's price) unless she is set to name her own. */
class FixedPlatePriceTest extends TestCase
{
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
        $this->travelTo(Carbon::parse('2026-11-08 20:00', 'Asia/Dhaka'));
        $area = Area::factory()->create(['delivery_fee_paisa' => 2500]);
        $this->kitchen = Kitchen::factory()->fixedPrice()->approved()->at(23.8069, 90.3654)->create(['area_id' => $area->id, 'daily_plates' => 3]);
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $c = Customer::factory()->create(['area_id' => $area->id, 'meal_slots' => ['lunch'], 'plates' => 1]);
        $this->pairAllowingShared($c, $this->kitchen, $am, User::factory()->admin()->create());
    }

    public function test_new_cooks_do_not_name_a_price(): void
    {
        $this->assertSame(false, Schema::getColumns('kitchens')
            ? (bool) collect(Schema::getColumns('kitchens'))->firstWhere('name', 'sets_price')['default'] : true);
    }

    public function test_she_sends_only_the_dish_and_it_goes_out_at_200(): void
    {
        $cook = $this->kitchen->user;
        $this->actingAs($cook, 'sanctum')->getJson('/api/v1/my/day')->assertOk();
        $this->assertSame(200, $this->actingAs($cook, 'sanctum')->getJson('/api/v1/kitchen')->json('data.fixed_price_taka'));

        $this->actingAs($cook, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মুরগি'])->assertOk();
        $this->assertSame(20000, CookMenu::sole()->price_paisa);

        // A price sent anyway is not used.
        $this->actingAs($cook, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মুরগি', 'price_taka' => 90])->assertOk();
        $this->assertSame(20000, CookMenu::sole()->price_paisa);

        $this->travelTo(Carbon::parse('2026-11-09 07:00', 'Asia/Dhaka'));
        $this->artisan('cook-days publish')->assertSuccessful();
        $this->assertSame(20000, Post::sole()->price_paisa);
    }

    public function test_the_admin_changes_the_price_and_one_cook_names_her_own(): void
    {
        AppSetting::put(FixedPlatePrice::KEY, ['paisa' => 18000]);
        $cook = $this->kitchen->user;
        $this->actingAs($cook, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'খিচুড়ি'])->assertOk();
        $this->assertSame(18000, CookMenu::sole()->price_paisa);

        $this->kitchen->update(['sets_price' => true]);
        $cook = $cook->fresh(); // a new request: her kitchen is read again
        $this->actingAs($cook, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'খিচুড়ি'])->assertStatus(422)->assertJsonValidationErrors('price_taka');
        $this->actingAs($cook, 'sanctum')->postJson('/api/v1/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'খিচুড়ি', 'price_taka' => 130])->assertOk();
        $this->assertSame(13000, CookMenu::sole()->price_paisa);
    }
}
