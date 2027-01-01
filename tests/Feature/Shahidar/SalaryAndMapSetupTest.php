<?php

namespace Tests\Feature\Shahidar;

use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Money\ShahidarPay;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F259 (owner, 30 Dec): monthly salary by default (no "আমার আয়"), and "ম্যাপ সেটআপ". */
class SalaryAndMapSetupTest extends TestCase
{
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Area $area;

    private User $am;

    private Kitchen $kitchen;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = Area::factory()->create();
        $this->kitchen = Kitchen::factory()->approved()->create(['area_id' => $this->area->id, 'location' => null]);
        $this->am = User::factory()->create();
        $this->am->assignRole(Roles::SHAHIDAR);
        $this->am->shahidarAreas()->attach($this->area);
        $this->customer = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch']]);
        $this->pairAllowingShared($this->customer, $this->kitchen, $this->am, User::factory()->admin()->create());
    }

    public function test_monthly_salary_is_the_default_and_hides_income(): void
    {
        // F262: per person — a new area manager is on a salary
        $this->am->forceFill(['am_pay' => null])->save();
        $this->assertFalse(ShahidarPay::perParcel($this->am->fresh()));
        $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/me')->assertJsonPath('data.am_per_parcel', false);
        $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/income')->assertJsonPath('data.per_parcel', false);

        AppSetting::put(ShahidarPay::KEY, ['type' => 'percent', 'value' => 5000]); // the rate alone doesn't put him on per parcel
        $this->assertFalse(ShahidarPay::perParcel($this->am->fresh()));
        $this->am->forceFill(['am_pay' => 'parcel'])->save();
        $this->assertTrue(ShahidarPay::perParcel($this->am->fresh()));
        $this->actingAs($this->am->fresh(), 'sanctum')->getJson('/api/v1/me')->assertJsonPath('data.am_per_parcel', true);
    }

    public function test_he_sets_a_pin_where_he_stands_only_after_confirming(): void
    {
        $list = $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/map-setup')->assertOk();
        $list->assertJsonPath('data.customers.0.id', $this->customer->id)->assertJsonPath('data.kitchens.0.id', $this->kitchen->id)
            ->assertJsonPath('data.kitchens.0.has_pin', false);
        $this->assertStringNotContainsString('lat', json_encode($list->json('data')));

        $url = "/api/v1/shahidar/map-setup/kitchens/{$this->kitchen->id}";
        $this->actingAs($this->am, 'sanctum')->postJson($url, ['lat' => 23.79, 'lng' => 90.42, 'accuracy' => 15])->assertJsonValidationErrors('confirm');
        $this->actingAs($this->am, 'sanctum')->postJson($url, ['lat' => 23.79, 'lng' => 90.42, 'accuracy' => 400, 'confirm' => true])->assertJsonValidationErrors('accuracy');
        $this->actingAs($this->am, 'sanctum')->postJson($url, ['lat' => 23.79, 'lng' => 90.42, 'accuracy' => 15, 'confirm' => true])->assertOk()
            ->assertJsonMissingPath('data');
        $k = $this->kitchen->fresh();
        $this->assertEqualsWithDelta(23.79, $k->location->lat, 0.0001);
        $this->assertSame($this->am->id, (int) $k->location_set_by);

        $this->actingAs($this->am, 'sanctum')->postJson("/api/v1/shahidar/map-setup/customers/{$this->customer->id}", ['lat' => 23.80, 'lng' => 90.41, 'accuracy' => 20, 'confirm' => true])->assertOk();
        $this->assertEqualsWithDelta(90.41, $this->customer->fresh()->location->lng, 0.0001);

        // Not paired with him — even in his own area: not listed, not his to set (owner, 31 Dec).
        $elsewhere = Customer::factory()->create(['area_id' => $this->area->id]);
        Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->actingAs($this->am, 'sanctum')->getJson('/api/v1/shahidar/map-setup')->assertJsonCount(1, 'data.customers')->assertJsonCount(1, 'data.kitchens');
        $this->actingAs($this->am, 'sanctum')->postJson("/api/v1/shahidar/map-setup/customers/{$elsewhere->id}", ['lat' => 23.8, 'lng' => 90.4, 'accuracy' => 10, 'confirm' => true])->assertNotFound();
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/shahidar/map-setup')->assertForbidden();
    }

    public function test_he_sends_a_fixed_price_cooks_menu_without_a_price(): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 18:00', 'Asia/Dhaka'));
        $this->kitchen->update(['sets_price' => false]);
        $this->actingAs($this->am, 'sanctum')->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/menu", ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ'])
            ->assertOk();
    }
}
