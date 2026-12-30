<?php

namespace Tests\Feature\Regular;

use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\FormLeads\Pages\ManageFormLeads;
use App\Models\Area;
use App\Models\Customer;
use App\Models\FormLead;
use App\Models\Kitchen;
use App\Models\Remark;
use App\Models\User;
use App\Services\Regular\Declines;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner (21 Dec): customers and leads who say no go to one list, with why and when to reach them again. */
class DeclinesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-21 10:00', 'Asia/Dhaka'));
        $this->admin = User::factory()->admin()->create();
        $this->area = Area::factory()->create(['name' => 'আফতাবনগর', 'for_customers' => true]);
        $this->actingAs($this->admin);
    }

    private function paired(): Customer
    {
        $c = Customer::factory()->create(['area_id' => $this->area->id, 'meal_slots' => ['lunch']]);
        $am = User::factory()->create();
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($this->area);
        app(PairCustomer::class)($c, Kitchen::factory()->approved()->create(['area_id' => $this->area->id]), $am, $this->admin);

        return $c->fresh();
    }

    public function test_a_customer_who_says_no_leaves_the_pair_with_why_and_a_far_follow_up(): void
    {
        $c = $this->paired();
        Livewire::test(ViewCustomer::class, ['record' => $c->getKey()])
            ->callAction('stop', ['decline_reason' => 'price', 'decline_note' => 'বাজেটে হয় না', 'when' => '3'])->assertHasNoActionErrors();

        $c->refresh();
        $this->assertSame(CustomerStatus::Stopped, $c->status);
        $this->assertSame('খাবার নেবেন না', $c->status->getLabel());
        $this->assertSame(['price', 'বাজেটে হয় না'], [$c->decline_reason, $c->decline_note]);
        $this->assertNull($c->pairing()->first());
        $r = Remark::where('user_id', $c->user_id)->open()->sole();
        $this->assertSame('2027-03-21', $r->follow_up_on->toDateString());
        $this->assertStringContainsString('দাম বেশি', $r->body);

        // when the day comes it is a follow-up like any other
        $this->travelTo(Carbon::parse('2027-03-21 09:00', 'Asia/Dhaka'));
        $this->assertTrue(Remark::due()->where('user_id', $c->user_id)->exists());
    }

    public function test_the_list_opens_on_who_eats_with_us_and_has_a_tab_each(): void
    {
        $eats = $this->paired();
        $waits = Customer::factory()->create(['area_id' => $this->area->id]);
        $no = $this->paired();
        app(Declines::class)->decline($no, 'taste', null, '2026-12-20', $this->admin); // due already
        Remark::create(['user_id' => $waits->user_id, 'body' => 'রবিবার ফোন', 'follow_up_on' => '2026-12-28']);

        Livewire::test(ListCustomers::class)->assertCanSeeTableRecords([$eats])->assertCanNotSeeTableRecords([$waits, $no]);
        Livewire::test(ListCustomers::class)->set('activeTab', 'waiting')->assertCanSeeTableRecords([$waits])->assertCanNotSeeTableRecords([$eats, $no]);
        Livewire::test(ListCustomers::class)->set('activeTab', 'declined')->assertCanSeeTableRecords([$no])->assertSee('খাবার পছন্দ হয়নি');
        Livewire::test(ListCustomers::class)->set('activeTab', 'followup')
            ->assertCanSeeTableRecords([$no, $waits], inOrder: true)->assertCanNotSeeTableRecords([$eats]);
        Livewire::test(ListCustomers::class)->set('activeTab', 'all')->assertCanSeeTableRecords([$eats, $waits, $no]);

        // yes again: back to waiting for a pair
        Livewire::test(ViewCustomer::class, ['record' => $no->getKey()])->callAction('restart');
        $this->assertSame(CustomerStatus::Waiting, $no->fresh()->status);
        $this->assertNull($no->fresh()->declined_at);
    }

    public function test_a_lead_who_says_no_leaves_the_leads_for_the_same_list(): void
    {
        $lead = FormLead::create(['meta_lead_id' => 'L1', 'name' => 'রাহেলা', 'phone' => '01712345678', 'area' => 'আফতাবনগর', 'status' => 'called']);
        Livewire::test(ManageFormLeads::class)->filterTable('campaign_name', []) // F254: a lead with no campaign is a filter away
            ->callTableAction('update', $lead, ['status' => 'outside', 'note' => 'উত্তরায় থাকেন', 'decline_reason' => 'outside', 'when' => '6', 'area_id' => $this->area->id])
            ->assertHasNoTableActionErrors();

        $lead->refresh();
        $c = $lead->user->customer;
        $this->assertSame(['outside', CustomerStatus::Stopped, 'outside'], [$lead->status, $c->status, $c->decline_reason]);
        $this->assertSame('2027-06-21', Remark::where('user_id', $c->user_id)->open()->sole()->follow_up_on->toDateString());
        Livewire::test(ManageFormLeads::class)->assertCanNotSeeTableRecords([$lead]); // gone from the leads' list
        Livewire::test(ListCustomers::class)->set('activeTab', 'declined')->assertCanSeeTableRecords([$c]);

        // someone already eating with us is not touched
        $eats = $this->paired();
        $lead2 = FormLead::create(['meta_lead_id' => 'L2', 'name' => 'x', 'phone' => $eats->user->phone, 'area' => 'আফতাবনগর', 'status' => 'called']);
        app(Declines::class)->fromLead($lead2, 'other', null, null, $this->admin, $this->area->id);
        $this->assertSame(CustomerStatus::Active, $eats->fresh()->status);
    }

    public function test_old_stopped_customers_and_refused_leads_join_the_list(): void
    {
        $stopped = $this->paired();
        $stopped->pairing()->first()->forceFill(['ended_at' => now(), 'end_reason' => 'শহরের বাইরে'])->save();
        $stopped->forceFill(['status' => CustomerStatus::Stopped])->save();
        FormLead::create(['meta_lead_id' => 'L3', 'name' => 'করিম', 'phone' => '01812345678', 'area' => 'আফতাবনগর', 'status' => 'not_interested', 'called_at' => '2026-12-01 10:00:00']);
        FormLead::create(['meta_lead_id' => 'L4', 'name' => 'কে', 'phone' => '01912345678', 'area' => 'চাঁদের দেশ', 'status' => 'not_interested']);

        $m = require database_path('migrations/2026_12_21_010000_customer_declines.php');
        $m->down();
        $m->up();

        $this->assertSame('শহরের বাইরে', $stopped->fresh()->decline_note);
        $this->assertTrue(Remark::where('user_id', $stopped->user_id)->open()->exists());
        $karim = User::where('phone', '01812345678')->first()->customer;
        $this->assertSame([CustomerStatus::Stopped, '2027-03-01'], [$karim->status, Remark::where('user_id', $karim->user_id)->open()->sole()->follow_up_on->toDateString()]);
        $this->assertNull(User::where('phone', '01912345678')->first()); // no area to put them in: left as a lead
        $this->assertSame(1, DB::table('customers')->where('source', 'ad_lead')->count());
    }
}
