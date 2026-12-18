<?php

namespace Tests\Feature\Regular;

use App\Filament\Pages\Money;
use App\Filament\Pages\OpsCashPage;
use App\Models\AppNotification;
use App\Models\CashHandover;
use App\Models\Kitchen;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\CashHandovers;
use App\Services\Orders\Settlements;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** F186 (owner, 11 Dec): cash rider → Operation Head → Dawat; the cook hears of her pickup; Dawat pays cooks itself. */
class CashChainTest extends TestCase
{
    use RefreshDatabase;

    private User $rider;

    private User $head;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dawat.orders.sms' => false, 'dawat.rounds.router' => 'straight', 'dawat.rounds.road_factor' => 1.0]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-12 11:00', 'Asia/Dhaka'));
        $this->seed(DatabaseSeeder::class);
        $this->artisan('demo:training', ['scenario' => 'delivery', '--keep' => true])->assertSuccessful();
        $this->rider = User::where('phone', '01400000001')->first();
        $this->head = User::where('phone', '01600000001')->first();
        $this->admin = User::where('phone', '01300000001')->first();
    }

    /** The rider's office trips: pick up at each cook, give at the office and take the cash. */
    private function deliverOffices(): void
    {
        $this->actingAs($this->rider);
        foreach (OfficeDrop::whereHas('orders', fn ($q) => $q->where('shahidar_id', $this->rider->id))->get() as $drop) {
            $round = $this->postJson("/api/v1/shahidar/drops/{$drop->id}/round/start", ['lat' => 23.786, 'lng' => 90.425])->assertOk()->json('data');
            // He writes each customer's name and number on the box at her door.
            $first = collect($round['stops'])->first();
            $this->assertNotEmpty($first['write']);
            $this->assertMatchesRegularExpression('/^018\d{8}$/', $first['write'][0]['phone']);
            foreach ($drop->orders()->distinct()->pluck('kitchen_id') as $kitchenId) {
                $this->postJson("/api/v1/shahidar/drops/{$drop->id}/pickup", ['kitchen_id' => $kitchenId])->assertOk();
            }
            $this->postJson("/api/v1/shahidar/drops/{$drop->id}/deliver", ['code' => $drop->code, 'cash_received' => true])->assertOk();
        }
    }

    public function test_the_cook_hears_her_boxes_were_taken_and_what_she_earns(): void
    {
        $this->deliverOffices();
        $cook = Kitchen::whereHas('orders', fn ($q) => $q->where('shahidar_id', $this->rider->id))->first();
        $note = AppNotification::where('user_id', $cook->user_id)->where('title', 'like', '%বক্স নিয়ে গেলেন%')->sole();
        $this->assertStringContainsString('পাবেন ৳', $note->body);
        $this->assertSame('/cook/money', $note->url);
    }

    public function test_cash_goes_rider_to_head_to_dawat(): void
    {
        $this->deliverOffices();
        $cash = CashHandovers::held($this->rider);
        $this->assertGreaterThan(0, $cash);

        // Rider: "অপারেশন হেডকে দিলাম" — the head is told; it is still his until she confirms.
        $this->actingAs($this->rider);
        $page = $this->postJson('/api/v1/shahidar/cash/handover')->assertOk()->json('data');
        $this->assertSame($cash, $page['waiting_paisa']);
        $this->assertSame(0, $page['not_given_paisa']);
        $this->assertSame($cash, CashHandovers::held($this->rider));
        $this->assertTrue(AppNotification::where('user_id', $this->head->id)->where('title', 'like', '%দিলেন — বুঝে নিন')->exists());

        // Head: "বুঝে পেয়েছি" — now hers.
        $h = CashHandover::sole();
        $this->actingAs($this->head, 'web');
        $this->get(OpsCashPage::getUrl())->assertOk()->assertSee($this->rider->name);
        Livewire::test(OpsCashPage::class)->callAction('got', arguments: ['id' => $h->id]);
        $this->assertSame(0, CashHandovers::held($this->rider));
        $this->assertSame($cash, CashHandovers::held($this->head));
        $this->assertTrue(AppNotification::where('user_id', $this->rider->id)->where('title', 'like', '%বুঝে পেয়েছেন%')->exists());

        // Head: "দাওয়াতকে দিলাম" — the admin is told and takes it on "টাকার হিসাব".
        Livewire::test(OpsCashPage::class)->callAction('giveDawat', data: ['note' => 'হাতে দিলাম']);
        $this->assertTrue(AppNotification::where('user_id', $this->admin->id)->where('title', 'like', '%দাওয়াতকে%দিলেন')->exists());
        $row = app(Settlements::class)->shahidarCash()->firstWhere(fn ($r) => $r['shahidar']->id === $this->head->id);
        $this->assertTrue($row['is_head']);
        $this->assertSame($cash, $row['said_given_paisa']);

        $this->actingAs($this->admin, 'web');
        Livewire::test(Money::class)->callAction('receiveCash', arguments: ['shahidar' => $this->head->id]);
        $this->assertSame(0, CashHandovers::held($this->head));
        $this->assertSame(0, Order::whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->where('collected_by', $this->rider->id)->count());
        $this->assertNotNull(CashHandover::whereNull('to_user_id')->sole()->confirmed_at);
    }

    public function test_head_says_not_got_and_the_cash_stays_with_the_rider(): void
    {
        $this->deliverOffices();
        $cash = CashHandovers::held($this->rider);
        $this->actingAs($this->rider)->postJson('/api/v1/shahidar/cash/handover')->assertOk();
        $this->actingAs($this->head, 'web');
        Livewire::test(OpsCashPage::class)->callAction('notGot', arguments: ['id' => CashHandover::sole()->id], data: ['note' => '৳১০০ কম']);
        $this->assertSame($cash, CashHandovers::held($this->rider));
        $this->assertSame(0, CashHandovers::held($this->head));
        $this->assertSame($cash, $this->actingAs($this->rider)->getJson('/api/v1/shahidar/cash')->json('data.not_given_paisa'));
    }

    public function test_riders_do_not_pay_cooks_at_the_door_now(): void
    {
        $this->deliverOffices();
        $this->actingAs($this->rider);
        $this->assertSame([], $this->getJson('/api/v1/shahidar/cash')->json('data.cooks_due'));
        $cook = Kitchen::whereHas('orders', fn ($q) => $q->where('shahidar_id', $this->rider->id))->first();
        $this->postJson("/api/v1/shahidar/kitchens/{$cook->id}/pay")->assertStatus(422);

        // Dawat pays her (bKash / by hand) and she hears it.
        $this->actingAs($this->admin, 'web');
        Livewire::test(Money::class)->callAction('payCook', arguments: ['kitchen' => $cook->id], data: ['method' => 'bkash', 'trx_ref' => 'BK777', 'note' => 'বিকাশে']);
        $this->assertStringContainsString('বিকাশে', AppNotification::where('user_id', $cook->user_id)->where('title', 'like', 'দাওয়াত আপনাকে%')->sole()->body);
    }
}
