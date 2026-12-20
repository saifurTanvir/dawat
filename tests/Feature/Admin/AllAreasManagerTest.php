<?php

namespace Tests\Feature\Admin;

use App\Actions\PairCustomer;
use App\Filament\Resources\Shahidars\Pages\ManageShahidars;
use App\Filament\Resources\Shahidars\ShahidarResource;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Delivery\Dispatch;
use App\Services\Geo\LaunchZones;
use App\Services\Regular\PairingSuggester;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner (20 Dec): an area manager can work in every area — the area's own managers come first. */
class AllAreasManagerTest extends TestCase
{
    use RefreshDatabase;

    private function manager(string $name, array $areas = [], bool $all = false): User
    {
        $u = User::factory()->create(['name' => $name, 'all_areas' => $all]);
        $u->assignRole(Roles::SHAHIDAR);
        $u->shahidarAreas()->sync(collect($areas)->pluck('id'));

        return $u;
    }

    public function test_an_all_areas_manager_works_everywhere_as_the_backup(): void
    {
        [$a, $b] = [Area::factory()->create(['for_customers' => true]), Area::factory()->create(['for_customers' => true])];
        $saifur = $this->manager('সাইফুর', [], true);
        $local = $this->manager('মহসিন', [$a]);

        // area a: its own manager first, then the backup
        $this->assertSame([$local->id, $saifur->id], app(PairingSuggester::class)->shahidars(Customer::factory()->create(['area_id' => $a->id]))->pluck('id')->all());
        $this->assertSame([$local->id, $saifur->id], array_keys(Dispatch::ridersOf($a->id)));
        // area b has nobody of its own — the backup is there
        $cb = Customer::factory()->create(['area_id' => $b->id]);
        $this->assertSame($saifur->id, app(PairingSuggester::class)->suggestShahidar($cb)?->id);
        $this->assertTrue($saifur->servesArea($b->id));
        $this->assertFalse($local->servesArea($b->id));

        // and may be paired there
        $pairing = app(PairCustomer::class)($cb, Kitchen::factory()->approved()->create(['area_id' => $b->id]), $saifur, User::factory()->admin()->create());
        $this->assertSame($saifur->id, $pairing->shahidar_id);

        // an area added later is his too
        $this->assertTrue($saifur->servesArea(Area::factory()->create()->id));
        $this->assertSame('সব এলাকা', $saifur->areasLabel());
    }

    public function test_admin_sets_all_areas_or_adds_a_whole_zone(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $key = array_search('মিরপুর', array_keys(LaunchZones::GROUPS), true);
        $mirpur = collect(LaunchZones::areaIds($key)); // the seeded areas
        $this->assertGreaterThan(3, $mirpur->count());
        $m = $this->manager('করিম', [Area::factory()->create()]);

        Livewire::test(ManageShahidars::class)
            ->mountTableAction('edit', $m)
            ->setTableActionData(['zone_pick' => [(string) $key]])
            ->assertTableActionDataSet(fn (array $d) => count($d['shahidarAreas']) === $mirpur->count() + 1)
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame($mirpur->count() + 1, $m->shahidarAreas()->count());

        Livewire::test(ManageShahidars::class)
            ->callTableAction('edit', $m, ['all_areas' => true])->assertHasNoTableActionErrors();
        $this->assertTrue($m->fresh()->all_areas);

        $new = ShahidarResource::createShahidar(['phone' => '01400000077', 'name' => 'নতুন', 'all_areas' => true]);
        $this->assertTrue($new->all_areas);
        $this->get(ShahidarResource::getUrl())->assertOk()->assertSee('সব এলাকা');
    }
}
