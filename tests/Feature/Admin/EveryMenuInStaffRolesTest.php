<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\CutoffsPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\OpsStatus;
use App\Filament\Pages\PairingsPage;
use App\Filament\Pages\PhoneContactsPage;
use App\Filament\Pages\RoundRoutes;
use App\Filament\Resources\Areas\AreaResource;
use App\Models\User;
use App\Support\AdminFeatures;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F178 (owner, 10 Dec): every admin menu is given from a staff role. */
class EveryMenuInStaffRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_menu_page_and_resource_is_in_a_feature_or_named_admin_only(): void
    {
        $panel = Filament::getPanel('admin');
        $missing = collect([...$panel->getPages(), ...$panel->getResources()])
            ->reject(fn ($c) => $c === Dashboard::class)
            ->filter(fn ($c) => $c::shouldRegisterNavigation())
            ->reject(fn ($c) => isset(AdminFeatures::PARTS[$c]) || in_array($c, AdminFeatures::ADMIN_ONLY, true))
            ->values()->all();

        $this->assertSame([], $missing, 'Add these to AdminFeatures::PARTS (or ADMIN_ONLY)');
        foreach (AdminFeatures::PARTS as $key) {
            $this->assertArrayHasKey($key, AdminFeatures::FEATURES);
        }
    }

    private function staffWith(string ...$features): User
    {
        $role = Role::create(['name' => 'টেস্ট ভূমিকা', 'guard_name' => 'web']);
        $role->syncPermissions(array_map(fn ($k) => Permission::findOrCreate(AdminFeatures::PREFIX.$k, 'web'), $features));
        $user = User::factory()->create(['phone' => '01300000002']);
        $user->assignRole($role);

        return $user->fresh();
    }

    public function test_the_new_lines_open_only_with_their_feature(): void
    {
        $calls = $this->staffWith('contacts');
        $this->assertTrue($calls->isStaff());
        $this->assertTrue(AdminFeatures::allows(OpsStatus::class, $calls));
        $this->assertTrue(AdminFeatures::allows(PhoneContactsPage::class, $calls));
        $this->assertFalse(AdminFeatures::allows(PairingsPage::class, $calls));
        $this->assertFalse(AdminFeatures::allows(RoundRoutes::class, $calls));
        $this->assertFalse(AdminFeatures::allows(CutoffsPage::class, $calls));
        $this->assertFalse(AdminFeatures::allows(AreaResource::class, $calls));

        $this->actingAs($calls, 'web');
        $this->assertTrue(PhoneContactsPage::canAccess());
        $this->assertFalse(PairingsPage::canAccess());
        $this->assertFalse(CutoffsPage::canAccess());
    }

    public function test_cutoffs_and_pairs_can_be_given(): void
    {
        $staff = $this->staffWith('cutoffs', 'customers', 'orders');
        $this->actingAs($staff, 'web');
        $this->assertTrue(CutoffsPage::canAccess());
        $this->assertTrue(PairingsPage::canAccess());
        $this->assertTrue(RoundRoutes::canAccess());
        $this->assertFalse(OpsStatus::canAccess());
        $this->get(CutoffsPage::getUrl())->assertOk();
    }
}
