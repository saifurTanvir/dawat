<?php

namespace Tests\Feature\Money;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\MoneyControlPage;
use App\Filament\Pages\MoneyHistoryPage;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\CookLedger;
use App\Services\Money\MoneyControl;
use App\Services\Money\MoneyControlExport;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\Settlements;
use App\Support\MoneyProof;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** F222 (owner, 19 Dec): all money from one page — status moves both ways, edits, channels, proof, Excel. */
class MoneyControlTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $rider;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        // F259: these tests are about pay per parcel (a monthly salary is the default)
        AppSetting::put(ShahidarPay::KEY, ['type' => 'percent', 'value' => 10000]);
        $this->travelTo(Carbon::parse('2026-11-07 15:00', 'Asia/Dhaka'));
        AppSetting::put(CookFees::KEY, ['platform_fee_type' => 'fixed', 'platform_fee_value' => 1500]);
        AppSetting::put(BoxCost::KEY, ['paisa' => 1500, 'cook_pct' => 40]);
        $this->admin = User::factory()->create(['name' => 'অ্যাডমিন']);
        $this->admin->assignRole(Roles::ADMIN);
        $this->rider = User::factory()->create(['name' => 'করিম']);
        $this->rider->assignRole(Roles::SHAHIDAR);
        $this->kitchen = Kitchen::factory()->approved()->create(['display_name' => 'মিলির রান্নাঘর']);
        $this->actingAs($this->admin);
    }

    private function box(int $food = 15000): Order
    {
        static $seq = 0;

        return Order::create([
            'service_date' => '2026-11-07', 'seq' => ++$seq, 'meal_slot' => MealSlot::Lunch, 'kitchen_id' => $this->kitchen->id,
            'customer_id' => Customer::factory()->create()->id, 'shahidar_id' => $this->rider->id, 'plates' => 1,
            'food_paisa' => $food, 'delivery_fee_paisa' => 2000, 'payment_method' => 'cash', 'status' => OrderStatus::Delivered,
        ])->fresh();
    }

    private function mc(): MoneyControl
    {
        return app(MoneyControl::class);
    }

    public function test_money_walks_the_chain_forward_with_channel_and_proof(): void
    {
        $o = $this->box();
        $this->assertSame('due', MoneyControl::stages($o)['customer']['state']);

        $this->mc()->move(collect([$o]), 'customer', 'paid', $this->admin, ['collector_id' => $this->rider->id]);
        $o->refresh();
        $this->assertSame('rider', MoneyControl::stages($o)['cash']['state']);
        $this->assertSame($this->rider->id, (int) $o->collected_by);

        $this->mc()->move(collect([$o]), 'cash', 'dawat', $this->admin, ['method' => 'bkash', 'trx_ref' => 'BK12345', 'proof' => ['money-proofs/a.jpg']]);
        $o->refresh();
        $in = Settlement::find($o->shahidar_settlement_id);
        $this->assertSame(['bkash', 'BK12345', ['money-proofs/a.jpg']], [$in->method, $in->trx_ref, $in->proof]);
        $this->assertSame($o->totalPaisa(), (int) $in->amount_paisa);
        $this->assertTrue(MoneyProof::seen('BK12345'));

        $this->mc()->move(collect([$o]), 'cook', 'paid', $this->admin, ['method' => 'nagad', 'trx_ref' => 'NG1']);
        $o->refresh();
        $this->assertSame(MoneyControl::cookGets($o), (int) Settlement::find($o->cook_settlement_id)->amount_paisa);
        $this->assertSame('nagad', Settlement::find($o->cook_settlement_id)->method);

        $this->mc()->move(collect([$o]), 'rider_pay', 'paid', $this->admin, []);
        $this->assertSame('paid', MoneyControl::stages($o->fresh())['rider_pay']['state']);
    }

    public function test_admin_taking_the_cash_puts_it_straight_in_dawats_box(): void
    {
        $o = $this->box();
        $this->mc()->move(collect([$o]), 'customer', 'paid', $this->admin, ['collector_id' => $this->admin->id, 'method' => 'cash']);
        $this->assertSame('dawat', MoneyControl::stages($o->fresh())['cash']['state']);
    }

    public function test_moving_back_needs_a_reason_and_takes_the_box_out_of_what_followed(): void
    {
        [$a, $b] = [$this->box(), $this->box()];
        $this->mc()->move(collect([$a, $b]), 'customer', 'paid', $this->admin, ['collector_id' => $this->rider->id]);
        $this->mc()->move(Order::whereIn('id', [$a->id, $b->id])->get(), 'cash', 'dawat', $this->admin, []);
        $sid = $a->fresh()->shahidar_settlement_id;
        $this->assertSame(2 * $a->totalPaisa(), (int) Settlement::find($sid)->amount_paisa);

        try {
            $this->mc()->move(collect([$a->fresh()]), 'customer', 'due', $this->admin, []);
            $this->fail('no reason');
        } catch (ValidationException) {
        }

        $this->mc()->move(collect([$a->fresh()]), 'customer', 'due', $this->admin, ['reason' => 'ভুল বক্সে লেখা']);
        $a->refresh();
        $this->assertNull($a->paid_at);
        $this->assertNull($a->shahidar_settlement_id);
        $this->assertSame($b->totalPaisa(), (int) Settlement::find($sid)->amount_paisa);
        $this->assertSame('ভুল বক্সে লেখা', ActivityLog::whereNotNull('reason')->latest('id')->value('reason'));

        // the last box out: the hand-over goes with it
        $this->mc()->move(collect([$b->fresh()]), 'cash', 'rider', $this->admin, ['reason' => 'গোনায় ভুল']);
        $this->assertNull(Settlement::find($sid));
    }

    public function test_editing_a_paid_box_leaves_an_adjustment_the_next_payout_squares(): void
    {
        $o = $this->box(15000);
        $this->mc()->move(collect([$o]), 'cook', 'paid', $this->admin, []);
        $before = MoneyControl::cookGets($o->fresh());

        $p = $this->mc()->preview($o->fresh(), ['food_paisa' => 17000]);
        $this->assertSame(2000, $p['after']['cook'] - $p['before']['cook']);

        $this->mc()->edit($o->fresh(), ['food_paisa' => 17000], 'দাম ভুল লেখা ছিল', $this->admin);
        $adj = MoneyAdjustment::sole();
        $this->assertSame(['kitchen', 2000], [$adj->party, (int) $adj->amount_paisa]);
        $this->assertSame(2000, (int) collect(app(CookLedger::class)->due($this->kitchen)['adjustments'])->sum('amount_paisa'));

        // next payout carries it
        $next = $this->box(10000);
        $s = app(Settlements::class)->payCook($this->kitchen, $this->admin, null, null, [$next->id]);
        $this->assertSame(MoneyControl::cookGets($next->fresh()) + 2000, (int) $s->amount_paisa);
        $this->assertNotNull($adj->fresh()->settled_at);
        $this->assertGreaterThan($before, MoneyControl::cookGets($o->fresh()));
    }

    public function test_the_page_shows_moves_and_exports_with_channels(): void
    {
        $o = $this->box();
        $this->mc()->move(collect([$o]), 'customer', 'paid', $this->admin, ['collector_id' => $this->admin->id, 'method' => 'bkash', 'trx_ref' => 'BKX9']);

        $this->get('/admin/taka/control')->assertOk()->assertSee('টাকার নিয়ন্ত্রণ')->assertSee('দাওয়াত পেয়েছে');
        $this->get('/admin/money')->assertRedirect('/admin/taka/money');
        $this->get('/admin/taka/history')->assertOk();
        // Sheet QA (25 Dec): searching by the customer's name gave a server error.
        Livewire::test(MoneyControlPage::class)->searchTable($o->customer->user->name)->assertCanSeeTableRecords([$o])
            ->searchTable('কেউ-নেই-এমন-নাম')->assertCountTableRecords(0);

        Livewire::test(MoneyControlPage::class)
            ->callTableAction('edit', $o, ['plates' => 1, 'food_paisa' => 160, 'delivery_fee_paisa' => 20, 'box_customer_paisa' => $o->box_customer_paisa / 100,
                'offer_paisa' => 0, 'receiver_paisa' => 0, 'platform_fee_paisa' => $o->platform_fee_paisa / 100, 'cook_offer_paisa' => 0,
                'cook_delivery_paisa' => $o->cook_delivery_paisa / 100, 'box_cook_paisa' => $o->box_cook_paisa / 100,
                'shahidar_fee_paisa' => $o->shahidar_fee_paisa / 100, 'ops_head_fee_paisa' => $o->ops_head_fee_paisa / 100,
                'status' => 'delivered', 'reason' => 'দাম বাড়ল'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(16000, (int) $o->fresh()->food_paisa);
        $this->assertSame('customer', MoneyAdjustment::sole()->party); // they paid less than the new price
        Livewire::test(MoneyHistoryPage::class)->assertCanSeeTableRecords(ActivityLog::whereNotNull('reason')->get());

        $path = tempnam(sys_get_temp_dir(), 't').'.xlsx';
        MoneyControlExport::write(Order::with(['shahidarSettlement', 'cookSettlement'])->get(), $path);
        $reader = new Reader;
        $reader->open($path);
        $cells = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_merge($cells, array_map('strval', $row->toArray()));
            }
        }
        $this->assertContains('BKX9', $cells);
        $this->assertContains('বিকাশ', $cells);
    }

    public function test_the_page_moves_one_box_and_many(): void
    {
        [$a, $b] = [$this->box(), $this->box()];
        Livewire::test(MoneyControlPage::class)
            ->callTableAction('move_customer', $a, ['to' => 'paid', 'collector_id' => $this->rider->id])
            ->assertHasNoTableActionErrors();
        $this->assertSame('rider', MoneyControl::stages($a->fresh())['cash']['state']);

        Livewire::test(MoneyControlPage::class)
            ->callTableBulkAction('bulk_customer', [$b], ['collector_id' => $this->admin->id, 'method' => 'bkash', 'trx_ref' => 'BULK1'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame('BULK1', Settlement::find($b->fresh()->shahidar_settlement_id)->trx_ref);
    }

    public function test_only_admins_change_money(): void
    {
        $head = User::factory()->create();
        $head->assignRole('Operation Head');
        $this->actingAs($head);
        $this->assertFalse(MoneyControlPage::canChange());
    }
}
