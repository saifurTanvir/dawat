<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Filament\Resources\Shahidars\Pages\ViewShahidar;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Kitchens\KitchenPlace;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F155: "কপি করে নতুন" — a new customer, cook or area manager from an existing one. */
class CloneActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_a_customer_is_copied_with_a_new_phone_and_name(): void
    {
        $area = Area::factory()->create(['is_active' => true, 'for_customers' => true]);
        $company = Company::create(['name' => 'গ্রামীণফোন', 'address' => 'জিপি হাউস', 'area_id' => $area->id, 'contact_user_id' => User::factory()->create()->id]);
        $source = Customer::factory()->create([
            'area_id' => $area->id, 'company_id' => $company->id, 'address' => 'জিপি হাউস, বসুন্ধরা',
            'meal_slots' => ['lunch'], 'plates' => 2, 'weekdays' => [0, 1, 2, 3, 4], 'billing' => 'monthly',
            'location' => new GeoPoint(23.8150, 90.4250),
        ]);
        $source->user->update(['name' => 'করিম (জিপি)', 'phone' => '01800000091']);

        $page = Livewire::test(ViewCustomer::class, ['record' => $source->getRouteKey()])
            ->mountAction('cloneCustomer')
            ->assertSchemaStateSet(['phone' => null, 'name' => 'করিম (জিপি)', 'company_id' => $company->id, 'plates' => 2], 'mountedActionSchema0');

        // The same phone again is refused.
        $page->setActionData(['phone' => '01800000091', 'name' => 'রহিম'])->callMountedAction()->assertHasActionErrors(['phone']);

        Livewire::test(ViewCustomer::class, ['record' => $source->getRouteKey()])
            ->callAction('cloneCustomer', ['phone' => '01800000092', 'name' => 'রহিম (জিপি)', 'welcome_sms' => false])
            ->assertHasNoActionErrors();

        $copy = Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000092'))->sole();
        $this->assertSame('রহিম (জিপি)', $copy->user->name);
        $this->assertSame([$area->id, $company->id, 'জিপি হাউস, বসুন্ধরা', 2, [0, 1, 2, 3, 4], 'monthly'],
            [$copy->area_id, $copy->company_id, $copy->address, $copy->plates, $copy->weekdays, $copy->billing]);
        $this->assertEqualsWithDelta(23.8150, $copy->location->lat, 0.0001);
        $this->assertSame('করিম (জিপি)', $source->user->fresh()->name, 'the original is untouched');
    }

    public function test_a_cook_is_copied_and_waits_for_approval(): void
    {
        $source = Kitchen::factory()->approved()->create(['pickup_address' => 'বাসা ৫, রোড ২']);
        app(KitchenPlace::class)->moveTo($source, new GeoPoint(23.7812, 90.4256));

        Livewire::test(ViewKitchen::class, ['record' => $source->getRouteKey()])
            ->callAction('cloneCook', ['phone' => $source->user->phone, 'name' => 'সুমা'])
            ->assertHasActionErrors(['phone']);

        Livewire::test(ViewKitchen::class, ['record' => $source->getRouteKey()])
            ->callAction('cloneCook', ['phone' => '01700000091', 'name' => 'সুমা', 'display_name' => 'সুমার রান্নাঘর'])
            ->assertHasNoActionErrors();

        $copy = Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000091'))->sole();
        $this->assertSame(['সুমার রান্নাঘর', 'বাসা ৫, রোড ২'], [$copy->display_name, $copy->pickup_address]);
        $this->assertFalse($copy->isApproved());
        $this->assertNotNull($copy->location);
    }

    public function test_an_area_manager_is_copied_with_the_same_areas(): void
    {
        $areas = Area::factory()->count(2)->create(['is_active' => true]);
        $source = User::factory()->create(['phone' => '01600000091', 'name' => 'করিম']);
        $source->assignRole(Roles::SHAHIDAR);
        $source->shahidarAreas()->sync($areas->pluck('id'));

        Livewire::test(ViewShahidar::class, ['record' => $source->getRouteKey()])
            ->callAction('cloneShahidar', ['phone' => '01600000091', 'name' => 'জামাল'])
            ->assertHasActionErrors(['phone']);

        Livewire::test(ViewShahidar::class, ['record' => $source->getRouteKey()])
            ->callAction('cloneShahidar', ['phone' => '01600000092', 'name' => 'জামাল'])
            ->assertHasNoActionErrors();

        $copy = User::where('phone', '01600000092')->sole();
        $this->assertTrue($copy->isShahidar());
        $this->assertEqualsCanonicalizing($areas->pluck('id')->all(), $copy->shahidarAreas()->pluck('areas.id')->all());
    }
}
