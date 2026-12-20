<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Areas\Pages\ManageAreas;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Resources\Kitchens\Pages\EditKitchen;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Filament\Support\EnglishSearch;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\BanglaSearch;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** F152: admin search boxes and dropdowns find Bangla names typed in English letters. */
class EnglishSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_mysql_builds_the_same_sound_key_as_php(): void
    {
        foreach (['উত্তর বাড্ডা', 'মিরপুর-১০', 'শেওড়াপাড়া', 'যাত্রাবাড়ী', 'খিলগাঁও', 'ক্যান্টনমেন্ট', 'Chawk Bazar (old)', 'বিশ্বরোড', null] as $text) {
            [$sql, $bindings] = BanglaSearch::sqlKey('?');
            $this->assertSame(BanglaSearch::key($text), DB::selectOne("SELECT {$sql} AS k", [$text, ...$bindings])->k, (string) $text);
        }
    }

    public function test_table_search_finds_bangla_names_typed_in_english(): void
    {
        $badda = Area::factory()->create(['name' => 'উত্তর বাড্ডা']);
        $gulshan = Area::factory()->create(['name' => 'গুলশান']);

        Livewire::test(ManageAreas::class)
            ->searchTable('badda')
            ->assertCanSeeTableRecords([$badda])
            ->assertCanNotSeeTableRecords([$gulshan])
            ->searchTable('বাড্ডা')
            ->assertCanSeeTableRecords([$badda])
            ->assertCanNotSeeTableRecords([$gulshan]);

        // Through a relationship column (the customer's name lives on the user).
        $rahima = Customer::factory()->create();
        $rahima->user->update(['name' => 'রহিমা বেগম']);
        $other = Customer::factory()->create();
        $other->user->update(['name' => 'সালমা']);

        Livewire::test(ListCustomers::class)->set('activeTab', 'all') // owner, 21 Dec: the list opens on paired customers
            ->searchTable('rahima begum')
            ->assertCanSeeTableRecords([$rahima])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_dropdowns_find_bangla_names_typed_in_english(): void
    {
        $badda = Area::factory()->create(['name' => 'উত্তর বাড্ডা']);
        $gulshan = Area::factory()->create(['name' => 'গুলশান']);

        // A field with a relationship.
        $edit = Livewire::test(EditKitchen::class, ['record' => Kitchen::factory()->create()->id])->instance();
        $field = $edit->form->getComponent(fn ($c) => $c instanceof Select && $c->getName() === 'area_id');
        $results = $field->getSearchResults('badda');
        $this->assertArrayHasKey($badda->id, $results);
        $this->assertArrayNotHasKey($gulshan->id, $results);

        // A filter with a relationship.
        $filters = Livewire::test(ListKitchens::class)->instance()->getTableFiltersForm();
        $filter = $filters->getComponent(fn ($c) => $c instanceof Select && str_ends_with($c->getStatePath(), '.area.value'));
        $results = $filter->getSearchResults('uttar badda');
        $this->assertSame('উত্তর বাড্ডা', $results[$badda->id]);
        $this->assertArrayNotHasKey($gulshan->id, $results);

        // A dropdown with a plain list of options.
        $plain = Select::make('area_id')->options([1 => 'উত্তর বাড্ডা', 2 => 'গুলশান']);
        $this->assertSame([1 => 'উত্তর বাড্ডা'], EnglishSearch::selectResults($plain, 'badda'));
    }

    public function test_top_search_bar_finds_bangla_names_typed_in_english(): void
    {
        // Cooks' own names are searched too: keep them from matching by chance (faker's "Ramon …").
        $kitchen = Kitchen::factory()->create(['display_name' => 'রহিমার রান্নাঘর']);
        $kitchen->user->update(['name' => 'রহিমা']);
        Kitchen::factory()->create(['display_name' => 'সালমার রান্নাঘর'])->user->update(['name' => 'সালমা']);

        $titles = KitchenResource::getGlobalSearchResults('rahima')->map(fn ($r) => (string) $r->title)->all();
        $this->assertSame(['রহিমার রান্নাঘর'], $titles);

        $customer = Customer::factory()->create();
        $customer->user->update(['name' => 'রহিমা বেগম']);
        $this->assertCount(1, CustomerResource::getGlobalSearchResults('Rahima'));
    }
}
