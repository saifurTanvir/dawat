<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Models\User;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner, 3 Dec: on a phone the area and zone filters closed the dropdown when tapped. */
class FiltersModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_filters_open_in_a_modal(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $layout = Livewire::test(ListKitchens::class)->instance()->getTable()->getFiltersLayout();

        $this->assertSame(FiltersLayout::Modal, $layout);
    }
}
