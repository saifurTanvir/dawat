<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\Area;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F174 (owner, 8 Dec): the admin can leave a customer with no day for now. */
class CustomerNoDaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_customer_can_be_saved_with_no_day(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $area = Area::factory()->create(['is_active' => true, 'for_customers' => true]);
        $c = Customer::factory()->create(['area_id' => $area->id, 'weekdays' => [0, 1, 2, 3, 4], 'meal_slots' => ['lunch'], 'address' => 'বাসা ৫']);

        Livewire::test(ListCustomers::class)->set('activeTab', 'all') // owner, 21 Dec: the list opens on paired customers
            ->callTableAction('edit', $c, ['weekdays' => []])
            ->assertHasNoTableActionErrors();

        $c->refresh();
        $this->assertSame([], $c->weekdays);
        $this->assertFalse($c->takesOn(now()->toDateString()));
        $this->assertStringContainsString('কোনো দিন বাছা নেই', $c->bookingSummary());
    }

    /** Owner (1 Jan): the customer's own page has the edit button too. */
    public function test_the_customer_page_edits_the_customer(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $area = Area::factory()->create(['is_active' => true, 'for_customers' => true]);
        $c = Customer::factory()->create(['area_id' => $area->id, 'weekdays' => [0, 1, 2, 3, 4], 'meal_slots' => ['lunch'], 'address' => 'বাসা ৫']);

        Livewire::test(ViewCustomer::class, ['record' => $c->getRouteKey()])
            ->assertActionVisible('edit')
            ->callAction('edit', ['address' => 'বাসা ৭, রোড ২'])
            ->assertHasNoActionErrors();
        $this->assertSame('বাসা ৭, রোড ২', $c->fresh()->address);
    }
}
