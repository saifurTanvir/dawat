<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Kitchens\Pages\EditKitchen;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F137: every area / zone dropdown in the admin can be filtered by typing. */
class AreaPickerSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_area_and_zone_filters_and_fields_are_searchable(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Area::factory()->create(['name' => 'উত্তর বাড্ডা']);

        $kitchens = Livewire::test(ListKitchens::class)->instance();
        $this->assertTrue($kitchens->getTable()->getFilter('area')->getSearchable());
        $this->assertTrue($kitchens->getTable()->getFilter('zone')->getSearchable());
        $this->assertTrue(Livewire::test(ListPosts::class)->instance()->getTable()->getFilter('area')->getSearchable());
        $this->assertTrue(Livewire::test(ListCustomers::class)->instance()->getTable()->getFilter('area_id')->getSearchable());

        $edit = Livewire::test(EditKitchen::class, ['record' => Kitchen::factory()->create()->id])->instance();
        $field = $edit->form->getComponent(fn ($c) => $c instanceof Select && $c->getName() === 'area_id');
        $this->assertTrue($field->isSearchable());

        // Other dropdowns are left as they were.
        $this->assertFalse($kitchens->getTable()->getFilter('status')->getSearchable());
    }
}
