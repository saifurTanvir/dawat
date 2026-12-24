<?php

namespace Tests\Feature\Admin;

use App\Enums\CustomerStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\PairingsPage;
use App\Filament\Widgets\Dashboard\PairsCard;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Admin\DashboardData;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F161: all customer–cook pairs on one page; the dashboard card counts them. */
class PairingsPageTest extends TestCase
{
    use RefreshDatabase;

    private Customer $paired;

    private Customer $waiting;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
        $area = Area::firstWhere('name', 'মেরুল বাড্ডা') ?? Area::factory()->create(['name' => 'মেরুল বাড্ডা']);
        $this->kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'display_name' => 'সালমার রান্নাঘর']);
        $am = User::factory()->create(['name' => 'করিম']);
        $am->assignRole(Roles::SHAHIDAR);

        $this->paired = Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Active]);
        Pairing::create(['customer_id' => $this->paired->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $am->id, 'started_at' => now()]);
        $this->waiting = Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Waiting]);
        // An ended pair does not count; a stopped customer is not "without a cook".
        $old = Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Active]);
        Pairing::create(['customer_id' => $old->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $am->id, 'started_at' => now()->subWeek(), 'ended_at' => now()->subDay()]);
        Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Stopped]);
    }

    public function test_counts(): void
    {
        $c = app(DashboardData::class)->pairCounts(null);
        $this->assertSame(['pairs' => 1, 'unpaired' => 2, 'cooks' => 1], $c);
    }

    public function test_page_lists_pairs_and_customers_without_a_cook(): void
    {
        $this->get(PairingsPage::getUrl())->assertOk()->assertSee('গ্রাহক–গৃহিণী জুটি');

        Livewire::test(PairingsPage::class)
            ->assertCanSeeTableRecords([$this->paired])->assertCountTableRecords(1)
            ->assertSee('সালমার রান্নাঘর')->assertSee('করিম')
            ->assertTableActionVisible('cookDetails', $this->paired)

            ->set('tab', 'unpaired')
            ->assertCountTableRecords(2)->assertCanSeeTableRecords([$this->waiting])
            ->assertTableActionExists('pair', record: $this->waiting);

        Livewire::withQueryParams(['zone' => '99'])->test(PairingsPage::class)->assertCountTableRecords(1);
        $other = array_search('বাড্ডা (টেস্ট অপারেশন)', DashboardData::zones(), true) === 0 ? '1' : '0';
        Livewire::withQueryParams(['zone' => $other])->test(PairingsPage::class)->assertCountTableRecords(0);
    }

    /** Sheet QA (25 Dec) found these two filters gave a server error. */
    public function test_filter_by_cook_and_by_area_manager(): void
    {
        $other = Kitchen::factory()->approved()->create(['area_id' => $this->kitchen->area_id]);
        $am = Pairing::where('customer_id', $this->paired->id)->value('shahidar_id');

        Livewire::test(PairingsPage::class)
            ->filterTable('kitchen', $this->kitchen->id)->assertCountTableRecords(1)->assertCanSeeTableRecords([$this->paired])
            ->filterTable('kitchen', $other->id)->assertCountTableRecords(0)
            ->resetTableFilters()
            ->filterTable('shahidar', $am)->assertCountTableRecords(1)
            ->resetTableFilters()->searchTable('সালমার')->assertCountTableRecords(1);
    }

    public function test_dashboard_card_links_to_the_page(): void
    {
        $this->get('/admin')->assertOk()->assertSeeLivewire(PairsCard::class);
        Livewire::test(PairsCard::class)
            ->assertSee('জন গ্রাহকের এখনো গৃহিণী নেই')
            ->assertSee(e(PairingsPage::link('unpaired')), false)
            ->assertSee(e(PairingsPage::link('paired')), false);
    }

    public function test_staff_without_customers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(PairingsPage::getUrl())->assertForbidden();
    }

    public function test_cook_details_card(): void
    {
        $card = (string) (new \ReflectionMethod(PairingsPage::class, 'cookCard'))->invoke(null, $this->kitchen);
        $this->assertStringContainsString('বাসার ঠিকানা', $card);
        $this->assertStringContainsString('নিয়মিত গ্রাহক (১)', $card);
        $this->assertStringContainsString('করিম', $card);
        $this->assertStringNotContainsString('lat', $card);
    }

    public function test_it_is_the_first_link_in_the_menu(): void
    {
        $this->assertSame('আজকের কাজ', PairingsPage::getNavigationGroup()); // owner, 19 Dec: menu by kind of work
        $this->assertLessThan(Dashboard::getNavigationSort(), PairingsPage::getNavigationSort());
    }
}
