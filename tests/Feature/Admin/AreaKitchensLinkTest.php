<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Areas\Pages\ManageAreas;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner, 3 Dec: an area's kitchen count opens that area's kitchens. */
class AreaKitchensLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_kitchen_count_links_to_the_areas_kitchens(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $area = Area::factory()->create();
        $mine = Kitchen::factory()->create(['area_id' => $area->id]);
        $other = Kitchen::factory()->create();

        Livewire::test(ManageAreas::class)
            ->assertSee('filters%5Barea%5D%5Bvalue%5D='.$area->id, false);

        Livewire::withQueryParams(['filters' => ['area' => ['value' => $area->id]]])
            ->test(ListKitchens::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other]);
    }
}
