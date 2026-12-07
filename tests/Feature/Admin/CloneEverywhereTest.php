<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Areas\Pages\ManageAreas;
use App\Filament\Resources\Companies\Pages\ManageCompanies;
use App\Filament\Resources\PriceGuides\Pages\ManagePriceGuides;
use App\Filament\Resources\Staff\Pages\ManageStaff;
use App\Filament\Resources\StaffRoles\Pages\ManageStaffRoles;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Models\Area;
use App\Models\Company;
use App\Models\PriceGuide;
use App\Models\Tag;
use App\Models\User;
use App\Support\Geo\GeoPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F156: "কপি করে নতুন" on every admin list where things are added. */
class CloneEverywhereTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_an_office_is_copied_with_its_contact_and_pin(): void
    {
        $area = Area::factory()->create(['is_active' => true]);
        $contact = User::factory()->create(['name' => 'জামিল', 'phone' => '01800000093']);
        $gp = Company::create(['name' => 'গ্রামীণফোন — জিপি হাউস', 'address' => 'বসুন্ধরা', 'area_id' => $area->id,
            'contact_user_id' => $contact->id, 'drop_note' => 'রিসেপশনে', 'location' => new GeoPoint(23.8150, 90.4250)]);

        Livewire::test(ManageCompanies::class)
            ->mountTableAction('clone', $gp)
            ->assertTableActionDataSet(['name' => 'গ্রামীণফোন — জিপি হাউস', 'contact_phone' => '01800000093', 'drop_note' => 'রিসেপশনে'])
            ->setTableActionData(['name' => 'গ্রামীণফোন — গুলশান', 'address' => 'গুলশান ১'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $copy = Company::where('name', 'গ্রামীণফোন — গুলশান')->sole();
        $this->assertSame([$area->id, $contact->id, 'রিসেপশনে', 'গুলশান ১'], [$copy->area_id, $copy->contact_user_id, $copy->drop_note, $copy->address]);
        $this->assertEqualsWithDelta(23.8150, $copy->location->lat, 0.0001);
        $this->assertSame('বসুন্ধরা', $gp->fresh()->address, 'the original is untouched');
    }

    public function test_an_area_copy_needs_a_new_name_and_keeps_the_rest(): void
    {
        $badda = Area::factory()->create(['name' => 'বাড্ডা', 'slug' => 'badda-test', 'center' => new GeoPoint(23.78, 90.42), 'delivery_fee_paisa' => 3000]);

        Livewire::test(ManageAreas::class)
            ->callTableAction('clone', $badda, [])
            ->assertHasTableActionErrors(['name', 'slug']);

        Livewire::test(ManageAreas::class)
            ->callTableAction('clone', $badda, ['name' => 'উত্তর বাড্ডা', 'slug' => 'badda-test-copy'])
            ->assertHasNoTableActionErrors();

        $copy = Area::where('slug', 'badda-test-copy')->sole();
        $this->assertSame(3000, $copy->delivery_fee_paisa);
        $this->assertEqualsWithDelta(23.78, $copy->center->lat, 0.0001);
    }

    public function test_price_guide_tag_role_and_staff_copies(): void
    {
        $item = PriceGuide::create(['title' => 'ভাত, মুরগি', 'price_paisa' => 15000]);
        Livewire::test(ManagePriceGuides::class)->callTableAction('clone', $item, ['title' => 'ভাত, গরু'])->assertHasNoTableActionErrors();
        $this->assertSame(15000, PriceGuide::where('title', 'ভাত, গরু')->sole()->price_paisa);

        $tag = Tag::create(['name' => 'ঝাল', 'slug' => 'jhal-test', 'type' => 'spice']);
        Livewire::test(ManageTags::class)->callTableAction('clone', $tag, ['name' => 'মিষ্টি', 'slug' => 'mishti'])->assertHasNoTableActionErrors();
        $this->assertSame($tag->type, Tag::where('slug', 'mishti')->sole()->type);

        Livewire::test(ManageStaffRoles::class)->callAction('create', ['name' => 'কল টিম', 'features' => ['contacts']]);
        $role = Role::where('name', 'কল টিম')->sole();
        Livewire::test(ManageStaffRoles::class)->callTableAction('clone', $role, ['name' => 'কল টিম ২'])->assertHasNoTableActionErrors();

        Livewire::test(ManageStaff::class)->callAction('create', [
            'name' => 'সুমি', 'phone' => '01600000093', 'email' => 'sumi@dawat.test', 'password' => 'call-team-2026', 'staff_role' => $role->id,
        ])->assertHasNoActionErrors();
        $sumi = User::where('phone', '01600000093')->sole();

        Livewire::test(ManageStaff::class)
            ->callTableAction('clone', $sumi, ['name' => 'রুমি', 'phone' => '01600000094', 'email' => 'rumi@dawat.test', 'password' => 'call-team-2027'])
            ->assertHasNoTableActionErrors();
        $rumi = User::where('phone', '01600000094')->sole();
        $this->assertSame('রুমি', $rumi->name);
        $this->assertTrue($rumi->hasRole('কল টিম'), 'the copy gets the same role');
    }
}
