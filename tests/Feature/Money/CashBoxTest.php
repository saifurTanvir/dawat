<?php

namespace Tests\Feature\Money;

use App\Filament\Pages\CashBoxPage;
use App\Models\CashEntry;
use App\Models\Kitchen;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Money\DawatCash;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** F220 (owner, 18 Dec): Dawat's cash box — in, out, balance and counts. */
class CashBoxTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_box_adds_up_what_came_in_and_went_out(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 20:00', 'Asia/Dhaka'));
        $admin = User::factory()->admin()->create();
        $rider = User::factory()->create(['name' => 'করিম']);
        $rider->assignRole(Roles::SHAHIDAR);
        $k = Kitchen::factory()->approved()->create();

        CashEntry::create(['on' => '2026-11-04', 'kind' => 'opening', 'method' => 'cash', 'amount_paisa' => 100000]);
        Settlement::create(['kind' => 'shahidar', 'shahidar_id' => $rider->id, 'orders_count' => 3, 'gross_paisa' => 51000, 'amount_paisa' => 51000, 'settled_by' => $admin->id]);
        Settlement::create(['kind' => 'cook', 'kitchen_id' => $k->id, 'orders_count' => 3, 'gross_paisa' => 45000, 'amount_paisa' => 40000, 'method' => 'bkash', 'settled_by' => $admin->id]);
        Settlement::create(['kind' => 'cook', 'kitchen_id' => $k->id, 'orders_count' => 1, 'gross_paisa' => 15000, 'amount_paisa' => 13000, 'cash_from_shahidar_id' => $rider->id, 'settled_by' => $rider->id]); // from his cash: not ours
        CashEntry::create(['on' => '2026-11-05', 'kind' => 'expense', 'category' => 'ads', 'method' => 'cash', 'amount_paisa' => 20000]);
        CashEntry::create(['on' => '2026-11-05', 'kind' => 'count', 'method' => 'cash', 'amount_paisa' => 130000]);

        $s = app(DawatCash::class)->summary('2026-11-05', '2026-11-05');
        $this->assertSame(['open' => 100000, 'in' => 51000, 'out' => 20000, 'close' => 131000], $s['methods']['cash']);
        $this->assertSame(['open' => 0, 'in' => 0, 'out' => 40000, 'close' => -40000], $s['methods']['bkash']);
        $this->assertSame(-1000, $s['counts'][0]['diff']); // ৳১০ short
        $this->assertCount(3, $s['lines']);

        $this->actingAs($admin);
        Livewire::test(CashBoxPage::class)->assertOk()->assertSee('দাওয়াতের ক্যাশবাক্স')->assertSee('করিম')
            ->callAction('expense', data: ['on' => '2026-11-05', 'category' => 'boxes', 'method' => 'cash', 'taka' => 300, 'note' => '৫০টা বক্স'])
            ->assertHasNoActionErrors();
        $this->assertSame(30000, CashEntry::where('category', 'boxes')->value('amount_paisa'));
    }
}
