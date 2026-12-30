<?php

namespace Tests\Feature\Admin;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Widgets\CallList;
use App\Models\Area;
use App\Models\CallRequest;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner (30 Dec): the work lists and the customers list open on what came from the New Year campaign's day on. */
class FreshStartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.fresh_start' => '2026-12-30 00:00:00']);
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_the_call_list_opens_on_the_new_ones(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 22:00', 'Asia/Dhaka'));
        $old = CallRequest::create(['phone' => '01711111111', 'reason' => 'আগের']);
        $this->travelTo(Carbon::parse('2026-12-30 09:00', 'Asia/Dhaka'));
        $new = CallRequest::create(['phone' => '01722222222', 'reason' => 'নতুন']);

        Livewire::test(CallList::class)->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$old])
            ->filterTable('fresh', null)->assertCanSeeTableRecords([$old, $new]);
    }

    public function test_customers_open_on_the_new_ones_and_those_with_a_cook(): void
    {
        $area = Area::factory()->create();
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'daily_plates' => 5]);

        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Asia/Dhaka'));
        $mk = fn () => Customer::factory()->create(['area_id' => $area->id, 'status' => CustomerStatus::Waiting, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        $oldWaiting = $mk();
        $oldPaired = $mk();
        app(PairCustomer::class)($oldPaired, $kitchen, $am, User::first());
        $this->travelTo(Carbon::parse('2026-12-30 10:00', 'Asia/Dhaka'));
        $new = $mk();

        Livewire::test(ListCustomers::class)->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$oldPaired])->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$oldWaiting])
            ->filterTable('fresh', null)->assertCanSeeTableRecords([$new, $oldPaired, $oldWaiting]);
    }
}
