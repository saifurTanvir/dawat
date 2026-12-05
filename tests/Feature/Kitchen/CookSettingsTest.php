<?php

namespace Tests\Feature\Kitchen;

use App\Models\Area;
use App\Models\Kitchen;
use App\Models\PinLink;
use App\Models\User;
use App\Services\Kitchens\KitchenPlace;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F151: address and pin at sign-up, her area from the pin, and her own settings page. */
class CookSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Area $merul;

    private Area $mirpur;

    private Area $north;

    protected function setUp(): void
    {
        parent::setUp();
        Area::query()->update(['is_active' => false]);
        $this->merul = Area::factory()->create(['name' => 'টেস্ট মেরুল', 'center' => GeoPoint::make(23.7730, 90.4260), 'radius_m' => 1500]);
        $this->mirpur = Area::factory()->create(['name' => 'টেস্ট মিরপুর', 'center' => GeoPoint::make(23.8070, 90.3680), 'radius_m' => 1500]);
        $this->north = Area::factory()->create(['name' => 'টেস্ট উত্তর বাড্ডা', 'center' => GeoPoint::make(23.7850, 90.4260), 'radius_m' => 1000]);
    }

    public function test_sign_up_needs_address_and_pin_and_takes_the_area_from_the_pin(): void
    {
        $user = User::factory()->create(['name' => 'সালমা']);
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/kitchen', ['display_name' => 'সালমার রান্নাঘর'])
            ->assertUnprocessable()->assertJsonValidationErrors(['pickup_address', 'lat', 'lng']);

        $this->postJson('/api/v1/kitchen', ['display_name' => 'সালমার রান্নাঘর', 'pickup_address' => 'বাড়ি ৫, রোড ২, মিরপুর', 'lat' => 23.8075, 'lng' => 90.3690])
            ->assertCreated()->assertJsonMissingPath('data.location');

        $k = Kitchen::sole();
        $this->assertSame($this->mirpur->id, $k->area_id);
        $this->assertSame('বাড়ি ৫, রোড ২, মিরপুর', $k->pickup_address);
        $this->assertNotNull($k->location);
    }

    public function test_settings_change_address_pin_and_area_without_ever_sending_coordinates(): void
    {
        $k = Kitchen::factory()->approved()->at(23.7731, 90.4262)->create(['area_id' => $this->merul->id]);
        $this->actingAs($k->user, 'sanctum');

        $this->getJson('/api/v1/kitchen/settings')->assertOk()
            ->assertJsonPath('data.has_location', true)->assertJsonPath('data.area', 'টেস্ট মেরুল')
            ->assertJsonMissingPath('data.lat')->assertJsonMissingPath('data.location');

        $this->putJson('/api/v1/kitchen/settings/address', ['pickup_address' => 'নতুন বাসা, রোড ৯'])->assertOk();
        $this->assertSame('নতুন বাসা, রোড ৯', $k->fresh()->pickup_address);

        // Moved a little, into the next area: saved at once, and her area follows.
        $this->putJson('/api/v1/kitchen/settings/location', ['lat' => 23.7851, 'lng' => 90.4261])
            ->assertOk()->assertJsonPath('status', 'saved')->assertJsonPath('data.area', 'টেস্ট উত্তর বাড্ডা');
        $this->assertSame($this->north->id, $k->fresh()->area_id);

        // Across town (Mirpur): far from her own area — an admin checks before it counts.
        $this->putJson('/api/v1/kitchen/settings/location', ['lat' => 23.8072, 'lng' => 90.3683])
            ->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame($this->north->id, $k->fresh()->area_id);
    }

    public function test_a_pin_far_from_every_area_waits_for_an_admin(): void
    {
        $k = Kitchen::factory()->approved()->at(23.7731, 90.4262)->create(['area_id' => $this->merul->id]);
        $this->actingAs($k->user, 'sanctum')
            ->putJson('/api/v1/kitchen/settings/location', ['lat' => 23.70, 'lng' => 90.50])
            ->assertOk()->assertJsonPath('status', 'review')->assertJsonPath('data.pin_waiting', true);
        $this->assertSame($this->merul->id, $k->fresh()->area_id);
        $this->assertSame(1, PinLink::query()->needsReview()->count());

        // A first pin far away still saves (nearest area), but is listed for the admin.
        $new = Kitchen::factory()->create(['location' => null, 'area_id' => null]);
        app(KitchenPlace::class)->moveTo($new, GeoPoint::make(23.70, 90.50));
        $this->assertNotNull($new->fresh()->location);
        $this->assertSame($this->merul->id, $new->fresh()->area_id);
        $this->assertSame(2, PinLink::query()->needsReview()->count());
    }

    public function test_more_numbers_are_added_checked_and_removed(): void
    {
        $k = Kitchen::factory()->approved()->create();
        $this->actingAs($k->user, 'sanctum');

        $this->postJson('/api/v1/kitchen/phones', ['phone' => '01700000009', 'note' => 'আমার WhatsApp', 'whatsapp' => true, 'calls' => false])
            ->assertCreated()->assertJsonPath('data.phones.0.phone', '01700000009')->assertJsonPath('data.phones.0.whatsapp', true);
        $this->postJson('/api/v1/kitchen/phones', ['phone' => '01700000009'])->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/kitchen/phones', ['phone' => $k->user->phone])->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/kitchen/phones', ['phone' => '123'])->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/kitchen/phones', ['phone' => '01700000008', 'whatsapp' => false, 'calls' => false])->assertJsonValidationErrors('calls');
        foreach (['01700000008', '01700000007', '01700000006'] as $p) {
            $this->postJson('/api/v1/kitchen/phones', ['phone' => $p])->assertCreated();
        }
        $this->postJson('/api/v1/kitchen/phones', ['phone' => '01700000005'])->assertJsonValidationErrors('phone');

        $id = $k->phones()->first()->id;
        $this->deleteJson("/api/v1/kitchen/phones/{$id}")->assertOk();
        $this->assertSame(3, $k->phones()->count());

        // Not hers: not found.
        $other = Kitchen::factory()->create();
        $theirs = $other->phones()->create(['phone' => '01700000004', 'calls' => true]);
        $this->deleteJson("/api/v1/kitchen/phones/{$theirs->id}")->assertNotFound();
    }

    public function test_area_manager_sees_her_other_numbers(): void
    {
        $k = Kitchen::factory()->approved()->create(['area_id' => $this->merul->id]);
        $k->phones()->create(['phone' => '01700000009', 'note' => 'ছেলে', 'whatsapp' => true, 'calls' => true]);
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($this->merul->id);

        $this->actingAs($am, 'sanctum')->getJson("/api/v1/shahidar/kitchens/{$k->id}")
            ->assertOk()->assertJsonPath('data.kitchen.phones.0.phone', '01700000009')->assertJsonMissingPath('data.kitchen.location');
    }
}
