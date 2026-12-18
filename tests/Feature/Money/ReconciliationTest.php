<?php

namespace Tests\Feature\Money;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\ReconcilePage;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\MoneyClose;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\MoneyCloses;
use App\Services\Money\Reconciliation;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** F221 (owner, 18 Dec): the account for any days adds up, closes nightly and goes to Excel. */
class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $rider;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-07 22:00', 'Asia/Dhaka')); // a Saturday night
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]);
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $this->rider = User::factory()->create(['name' => 'করিম']);
        $this->rider->assignRole(Roles::SHAHIDAR);
        $this->kitchen = Kitchen::factory()->approved()->create(['display_name' => 'মিলির রান্নাঘর']);
    }

    private function box(string $date, bool $paid): Order
    {
        static $seq = 0;
        $o = Order::create([
            'service_date' => $date, 'seq' => ++$seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $this->kitchen->id,
            'customer_id' => Customer::factory()->create()->id, 'shahidar_id' => $this->rider->id, 'plates' => 1,
            'food_paisa' => 15000, 'delivery_fee_paisa' => 2000, 'payment_method' => 'cash', 'status' => OrderStatus::Delivered,
        ]);
        if ($paid) {
            $o->forceFill(['paid_at' => now(), 'collected_by' => $this->rider->id])->save();
        }

        return $o->fresh();
    }

    public function test_the_period_adds_up_and_finds_what_does_not(): void
    {
        $paid = $this->box('2026-11-06', true);
        $this->box('2026-11-06', false); // delivered yesterday, nobody wrote the money

        $r = app(Reconciliation::class)->period('2026-11-06', '2026-11-07'); // paid tonight, delivered yesterday
        $this->assertSame(2, $r['totals']['boxes']);
        $this->assertSame(2 * $paid->totalPaisa(), $r['totals']['customers_owe']);
        $this->assertSame($paid->totalPaisa(), $r['totals']['riders_cash']);
        $this->assertSame($paid->totalPaisa(), $r['totals']['riders_held']);
        // profit = what customers pay − what the cook gets − the box − rider/ops pay
        $cook = 15000 - (int) $paid->platform_fee_paisa - (int) $paid->cook_delivery_paisa - 600;
        $this->assertSame(2 * ($paid->totalPaisa() - $cook - 1500 - (int) $paid->shahidar_fee_paisa - (int) $paid->ops_head_fee_paisa), $r['profit']['net']);
        $whats = $r['mismatches']->pluck('what')->all();
        $this->assertContains('টাকা নেওয়া লেখা হয়নি', $whats);
        $this->assertContains('রাইডারের হাতে টাকা রয়ে গেছে', $whats);
    }

    public function test_saturday_night_closes_the_day_and_the_week_with_excel_and_notices_later_changes(): void
    {
        Storage::fake('local');
        $o = $this->box('2026-11-07', true);
        $this->artisan('money:close')->assertSuccessful();

        $this->assertSame(['day', 'week'], MoneyClose::orderBy('id')->pluck('kind')->all());
        $week = MoneyClose::where('kind', 'week')->sole();
        $this->assertSame('2026-11-01', $week->period_from->toDateString());
        Storage::disk('local')->assertExists($week->file);

        $reader = new Reader;
        $reader->open(Storage::disk('local')->path($week->file));
        $names = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $names[] = $sheet->getName();
        }
        $reader->close();
        $this->assertSame(['সারাংশ', 'বক্স', 'গ্রাহক', 'গৃহিণী', 'রাইডার', 'ক্যাশবাক্স', 'অমিল'], $names);

        $this->assertSame([], app(MoneyCloses::class)->changedSince($week));
        $o->forceFill(['food_paisa' => 20000])->save();
        $this->assertNotSame([], app(MoneyCloses::class)->changedSince($week->fresh()));
    }

    public function test_the_admin_page_shows_the_account_and_gives_the_excel(): void
    {
        $this->box('2026-11-07', true);
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ReconcilePage::class)->assertOk()->assertSee('হিসাব মেলানো')->assertSee('মিলির রান্নাঘর')->assertSee('করিম')
            ->call('download')->assertFileDownloaded();
    }
}
