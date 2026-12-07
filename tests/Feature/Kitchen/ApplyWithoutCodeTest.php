<?php

namespace Tests\Feature\Kitchen;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Geo\GeoPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F168: a cook or a regular customer applies with just a number — no SMS code, no sign-in. */
class ApplyWithoutCodeTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = Area::factory()->create(['name' => 'টেস্ট মেরুল', 'center' => GeoPoint::make(23.7730, 90.4260), 'radius_m' => 1500, 'is_active' => true, 'for_customers' => true]);
    }

    private function cook(array $extra = []): array
    {
        return $extra + ['phone' => '০১৭০০০০০০০৫', 'name' => 'সালমা', 'display_name' => 'সালমার রান্নাঘর', 'pickup_address' => 'বাড়ি ৫, রোড ২', 'lat' => 23.7731, 'lng' => 90.4262];
    }

    private function regular(array $extra = []): array
    {
        return $extra + ['phone' => '01800000005', 'name' => 'জামান', 'area_id' => $this->area->id, 'address' => 'বাসা ১২, রোড ৩', 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4]];
    }

    public function test_a_cook_applies_with_just_her_number_and_is_not_signed_in(): void
    {
        $this->postJson('/api/v1/apply/cook', $this->cook())->assertCreated()
            ->assertJsonMissingPath('token')->assertJsonPath('message', fn ($m) => str_contains($m, '01700000005'));

        $k = Kitchen::sole();
        $this->assertSame(KitchenStatus::Pending, $k->status);
        $this->assertSame('01700000005', $k->user->phone);
        $this->assertSame('সালমা', $k->user->name);
        $this->assertNull($k->user->phone_verified_at, 'the team checks the number when they call');
        $this->assertSame($this->area->id, $k->area_id);
        $this->assertNotNull($k->location);
        $this->assertGuest('sanctum');

        // The same number again: no second kitchen.
        $this->postJson('/api/v1/apply/cook', $this->cook())->assertJsonValidationErrors('phone');
        $this->assertSame(1, Kitchen::count());
    }

    public function test_cook_application_checks_its_fields(): void
    {
        $this->postJson('/api/v1/apply/cook', ['phone' => '12345'])
            ->assertJsonValidationErrors(['phone', 'name', 'display_name', 'pickup_address', 'lat']);
    }

    public function test_an_existing_account_keeps_its_name(): void
    {
        User::factory()->create(['phone' => '01700000005', 'name' => 'আগের নাম']);
        $this->postJson('/api/v1/apply/cook', $this->cook())->assertCreated();
        $this->assertSame('আগের নাম', Kitchen::sole()->user->name);
        $this->assertSame(1, User::where('phone', '01700000005')->count());
    }

    public function test_a_regular_customer_applies_with_just_a_number(): void
    {
        $this->postJson('/api/v1/apply/regular', $this->regular())->assertCreated()->assertJsonMissingPath('token');

        $c = Customer::sole();
        $this->assertSame(CustomerStatus::Waiting, $c->status);
        $this->assertSame('01800000005', $c->user->phone);
        $this->assertSame('জামান', $c->user->name);
        $this->assertSame(['lunch'], $c->meal_slots);

        // Already waiting or active: left alone.
        $this->postJson('/api/v1/apply/regular', $this->regular(['plates' => 3]))->assertJsonValidationErrors('phone');
        $this->assertSame(1, $c->fresh()->plates);

        // Stopped earlier: the application turns it back on.
        $c->forceFill(['status' => CustomerStatus::Stopped])->save();
        $this->postJson('/api/v1/apply/regular', $this->regular(['plates' => 2]))->assertCreated();
        $this->assertSame(CustomerStatus::Waiting, $c->fresh()->status);
        $this->assertSame(2, $c->fresh()->plates);
    }

    public function test_regular_application_checks_its_fields(): void
    {
        $this->postJson('/api/v1/apply/regular', [])->assertJsonValidationErrors(['phone', 'name', 'area_id', 'address', 'meal_slots', 'weekdays']);
    }

    public function test_the_join_pages_are_open_without_signing_in(): void
    {
        $this->get('/cook/join')->assertOk();
        $this->get('/regular/join')->assertOk();
    }
}
