<?php

namespace Tests\Feature\Admin;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\DashboardList;
use App\Filament\Widgets\Dashboard\AttentionNow;
use App\Filament\Widgets\Dashboard\PeopleCards;
use App\Filament\Widgets\Dashboard\TodayBoard;
use App\Filament\Widgets\Dashboard\TrendChart;
use App\Filament\Widgets\Dashboard\ZoneTable;
use App\Filament\Widgets\DawatStats;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Admin\DashboardData;
use App\Services\Geo\LaunchZones;
use App\Services\Orders\Delivery;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** F149: the dashboard by zone — people, today's boxes, what needs us now, the trend. */
class DashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    private Kitchen $kitchen;

    private User $manager;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 13:00', 'Asia/Dhaka'));
        $this->actingAs(User::factory()->admin()->create());

        $badda = Area::firstWhere('name', 'মেরুল বাড্ডা') ?? Area::factory()->create(['name' => 'মেরুল বাড্ডা']);
        $this->kitchen = Kitchen::factory()->approved()->create(['area_id' => $badda->id, 'daily_plates' => 5]);
        Kitchen::factory()->create(['area_id' => $badda->id, 'status' => KitchenStatus::Pending]);
        $this->manager = User::factory()->create(['name' => 'করিম']);
        $this->manager->assignRole(Roles::SHAHIDAR);
        $this->manager->shahidarAreas()->attach($badda->id);
        $customer = Customer::factory()->create(['area_id' => $badda->id, 'status' => CustomerStatus::Active, 'meal_slots' => ['lunch'], 'plates' => 2]);
        Pairing::create(['customer_id' => $customer->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $this->manager->id, 'started_at' => now()]);
        Customer::factory()->create(['area_id' => $badda->id, 'status' => CustomerStatus::Waiting]);
    }

    private function order(OrderStatus $status, array $extra = []): Order
    {
        return Order::create($extra + [
            'service_date' => '2026-12-05', 'seq' => ++$this->seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $this->kitchen->id,
            'shahidar_id' => $this->manager->id, 'plates' => 1, 'food_paisa' => 12000, 'delivery_fee_paisa' => 3000,
            'status' => $status, 'title' => 'ভাত, ডাল', 'payment_method' => 'cash',
        ]);
    }

    private function baddaZone(): int
    {
        return array_search('বাড্ডা (টেস্ট অপারেশন)', DashboardData::zones(), true);
    }

    public function test_badda_areas_count_only_in_the_badda_zone(): void
    {
        $data = app(DashboardData::class);
        $badda = Area::where('name', 'মেরুল বাড্ডা')->value('id');
        $this->assertSame($this->baddaZone(), $data->zoneOfArea()[$badda]);
        $this->assertContains('মেরুল বাড্ডা', collect(LaunchZones::GROUPS)->except('বাড্ডা (টেস্ট অপারেশন)')->flatten()->all(), 'the overlap this rule exists for');

        $zones = $data->zoneTable('2026-12-05');
        $this->assertCount(1, $zones);
        $this->assertSame('বাড্ডা (টেস্ট অপারেশন)', $zones[0]['name']);
        $this->assertSame(1, $zones[0]['row']['cooks']);
        $this->assertSame(1, $zones[0]['row']['customers']);
        $this->assertSame(1, $zones[0]['row']['managers']);
    }

    public function test_zone_table_survives_cooks_with_no_area(): void
    {
        // Live, 6 Dec: approved cooks without an area broke the zone card ("" as an area id).
        Kitchen::factory()->approved()->create(['area_id' => null, 'daily_plates' => 2]);
        $zones = app(DashboardData::class)->zoneTable('2026-12-05');
        $this->assertNotEmpty($zones);
    }

    public function test_people_and_capacity(): void
    {
        $data = app(DashboardData::class);
        $p = $data->people(null, '2026-12-05');
        $this->assertSame(1, $p['cooks']);
        $this->assertSame(1, $p['cooks_pending']);
        $this->assertSame(1, $p['customers']);
        $this->assertSame(1, $p['customers_waiting']);
        $this->assertSame(1, $p['managers']);
        $this->assertSame(1, $p['zones_live']);

        $cap = $data->capacity(null);
        $this->assertSame(5, $cap['lunch']['capacity']);
        $this->assertSame(2, $cap['lunch']['booked']);
        $this->assertSame(3, $cap['lunch']['free']);

        // Another zone sees none of it.
        $other = $this->baddaZone() === 0 ? 1 : 0;
        $this->assertSame(0, $data->people($other, '2026-12-05')['cooks']);
    }

    public function test_funnel_and_money(): void
    {
        $this->order(OrderStatus::Booked);
        $this->order(OrderStatus::Booked, ['ready_at' => now()->subMinutes(5)]);
        $this->order(OrderStatus::PickedUp);
        $this->order(OrderStatus::Delivered, ['paid_at' => now(), 'collected_by' => $this->manager->id, 'platform_fee_paisa' => 1000, 'shahidar_fee_paisa' => 2000]);
        $this->order(OrderStatus::Cancelled);

        $f = app(DashboardData::class)->funnel(null, '2026-12-05')['lunch'];
        $this->assertSame([4, 1, 1, 1, 1, 1], [$f['total'], $f['waiting'], $f['ready'], $f['picked'], $f['delivered'], $f['cancelled']]);

        $m = app(DashboardData::class)->money(null, '2026-12-05');
        $this->assertSame(15000, $m['collected']);
        $delivered = Order::where('status', OrderStatus::Delivered)->sole();
        $this->assertSame((int) $delivered->platform_fee_paisa + (int) $delivered->cook_delivery_paisa + 3000 - (int) $delivered->shahidar_fee_paisa, $m['revenue']);
        $this->assertSame(15000, $m['cash_held']);
    }

    public function test_attention_lists_late_pickups_codeless_handovers_and_big_cash(): void
    {
        $this->order(OrderStatus::Booked, ['ready_at' => now()->subMinutes(45)]);
        $this->order(OrderStatus::Booked, ['ready_at' => now()->subMinutes(10)]);
        $this->order(OrderStatus::Delivered, ['confirm_method' => Delivery::BY_SHAHIDAR_TAP]);
        $this->order(OrderStatus::Delivered, ['paid_at' => now(), 'collected_by' => $this->manager->id, 'food_paisa' => DashboardData::CASH_ALERT_PAISA]);

        $kinds = collect(app(DashboardData::class)->attention(null))->countBy('kind');
        $this->assertSame(1, $kinds['late']);
        $this->assertSame(1, $kinds['nocode']);
        $this->assertSame(1, $kinds['cash']);
        // Past the menu deadline, she has a regular customer and sent nothing.
        $this->assertSame(1, $kinds['menu']);
    }

    public function test_dashboard_renders_with_filters_and_reports_moved(): void
    {
        $this->order(OrderStatus::Delivered);

        $this->get('/admin')->assertOk()
            ->assertSeeLivewire(PeopleCards::class)
            ->assertSeeLivewire(TodayBoard::class)
            ->assertSeeLivewire(ZoneTable::class)
            ->assertSeeLivewire(TrendChart::class)
            ->assertSeeLivewire(AttentionNow::class)
            ->assertDontSeeLivewire(DawatStats::class);

        $filters = ['zone' => (string) $this->baddaZone(), 'day' => 'today'];
        Livewire::test(TodayBoard::class, ['pageFilters' => $filters])->assertSee('বাড্ডা (টেস্ট অপারেশন)')->assertSee('পৌঁছেছে');
        Livewire::test(ZoneTable::class, ['pageFilters' => $filters])->assertSee('মেরুল বাড্ডা');
        Livewire::test(PeopleCards::class, ['pageFilters' => $filters])->assertSee('নিয়মিত গ্রাহক');
        Livewire::test(TodayBoard::class, ['pageFilters' => ['day' => 'yesterday']])->assertSee('গতকাল');
        Livewire::test(TrendChart::class)->set('filter', '30')->assertOk();
        Livewire::test(AttentionNow::class)->assertOk();

        $this->get('/admin/stats')->assertOk()->assertSeeLivewire(DawatStats::class);
    }

    public function test_every_number_opens_its_list(): void
    {
        $this->order(OrderStatus::Booked, ['ready_at' => now()->subMinutes(45)]);
        $this->order(OrderStatus::Delivered, ['confirm_method' => Delivery::BY_SHAHIDAR_TAP]);
        $zone = $this->baddaZone();

        foreach (array_keys(DashboardData::LISTS) as $list) {
            $this->get(DashboardList::link($list, $zone, null, 'lunch'))->assertOk()->assertSee(DashboardData::LISTS[$list]);
        }

        // The rows are the ones the number counted.
        Livewire::withQueryParams(['list' => 'boxes_late', 'zone' => $zone])->test(DashboardList::class)
            ->assertCountTableRecords(1)->assertSee($this->kitchen->display_name);
        Livewire::withQueryParams(['list' => 'cooks_pending'])->test(DashboardList::class)->assertCountTableRecords(1);
        Livewire::withQueryParams(['list' => 'customers_waiting'])->test(DashboardList::class)->assertCountTableRecords(1);
        Livewire::withQueryParams(['list' => 'cooks_no_menu', 'slot' => 'lunch'])->test(DashboardList::class)->assertCountTableRecords(1);
        Livewire::withQueryParams(['list' => 'managers_today'])->test(DashboardList::class)->assertCountTableRecords(1);
        Livewire::withQueryParams(['list' => 'boxes_delivered', 'day' => 'yesterday'])->test(DashboardList::class)->assertCountTableRecords(0);

        // The dashboard links to them.
        Livewire::test(TodayBoard::class, ['pageFilters' => ['zone' => (string) $zone]])
            ->assertSee(e(DashboardList::link('boxes_ready', $zone, null, 'lunch')), false);
        Livewire::test(PeopleCards::class)->assertSee(e(DashboardList::link('cooks_pending')), false);
        Livewire::test(ZoneTable::class)->assertSee(e(DashboardList::link('customers', $zone)), false);
        $this->assertSame(DashboardList::link('boxes_nocode', null), collect(app(DashboardData::class)->attention(null))->firstWhere('kind', 'nocode')['url']);
    }

    public function test_lists_are_closed_to_staff_without_the_feature(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $this->get(DashboardList::getUrl(['list' => 'customers']))->assertForbidden();
    }
}
