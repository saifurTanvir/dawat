<?php

namespace Tests\Feature\Ads;

use App\Enums\CustomerStatus;
use App\Filament\Resources\FormLeads\Pages\ManageFormLeads;
use App\Jobs\SendCustomerWelcome;
use App\Models\AppNotification;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FormLead;
use App\Models\User;
use App\Services\Ads\LeadAds;
use App\Services\Messenger\Graph;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F195 (owner, 15 Dec): Meta lead-form leads in the admin panel for Customer Experience. */
class FormLeadsTest extends TestCase
{
    use RefreshDatabase;

    private User $cx;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.messenger.app_secret' => 'test-secret',
            'services.messenger.page_token' => 'page-token',
            'services.messenger.graph' => 'https://graph.test',
        ]);
        User::factory()->admin()->create();
        $this->cx = User::factory()->create(['name' => 'সেবা']);
        $this->cx->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());
    }

    private function lead(string $id, string $area, string $phone = '+8801812345678'): array
    {
        return [
            'id' => $id, 'created_time' => '2026-12-30T05:10:00+0000', 'form_id' => 'F1', // F254: in the New Year campaign's days, so the list shows it
            'ad_id' => 'A1', 'ad_name' => 'একই হাঁড়ি', 'campaign_name' => 'অফিস লাঞ্চ',
            'field_data' => [
                ['name' => 'full_name', 'values' => ['রাকিব হাসান']],
                ['name' => 'phone_number', 'values' => [$phone]],
                ['name' => 'আপনার অফিস কোন এলাকায়?', 'values' => [$area]],
                ['name' => 'অফিসের নাম আর ভবন', 'values' => ['Monoputo IT, কনফিডেন্স টাওয়ার']],
                ['name' => 'অফিসে কতজন একসাথে খেতে পারেন?', 'values' => ['২–৪ জন']],
            ],
        ];
    }

    /** Owner (30 Dec): the list opens on the New Year campaign only — nothing old by default; the old ones are a filter away. */
    public function test_the_list_opens_on_the_new_year_campaign(): void
    {
        app(LeadAds::class)->store(['created_time' => '2026-12-20T05:10:00+0000'] + $this->lead('OLD', 'বনানী', '+8801812345671'));
        $old = FormLead::where('meta_lead_id', 'OLD')->firstOrFail();
        $this->actingAs($this->cx);

        // No New Year lead yet: the list is empty, not the old campaign.
        Livewire::test(ManageFormLeads::class)->assertCanNotSeeTableRecords([$old])->assertCountTableRecords(0);

        // A campaign that started on 30 Dec counts as the new one, whatever its name.
        app(LeadAds::class)->store(['campaign_name' => 'অফিস লাঞ্চ — জানুয়ারি'] + $this->lead('NEW', 'গুলশান', '+8801812345672'));
        $new = FormLead::where('meta_lead_id', 'NEW')->firstOrFail();
        Livewire::test(ManageFormLeads::class)
            ->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$old])
            ->filterTable('campaign_name', ['অফিস লাঞ্চ'])->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$new])
            ->filterTable('campaign_name', [])->assertCanSeeTableRecords([$old, $new]);
    }

    public function test_pull_saves_each_lead_once_and_tells_customer_experience(): void
    {
        Http::fake([
            'graph.test/1482964881559150/leadgen_forms*' => Http::response(['data' => [['id' => 'F1', 'name' => 'অফিস লাঞ্চ ফর্ম']]]),
            'graph.test/F1/leads*' => Http::response(['data' => [$this->lead('L1', 'বাড্ডা'), $this->lead('L2', 'অন্য এলাকা', '01912345678')]]),
        ]);

        $r = app(LeadAds::class)->pull();
        $this->assertSame([true, 2], [$r['ok'], $r['new']]);
        $this->assertSame(0, app(LeadAds::class)->pull()['new']); // same leads again: nothing new

        $in = FormLead::where('meta_lead_id', 'L1')->firstOrFail();
        $this->assertSame(['রাকিব হাসান', '01812345678', 'বাড্ডা', 'new', false], [$in->name, $in->phone, $in->area, $in->status, $in->outside]);
        $this->assertSame('Monoputo IT, কনফিডেন্স টাওয়ার', $in->office);
        $this->assertSame('অফিস লাঞ্চ ফর্ম', $in->form_name);

        $out = FormLead::where('meta_lead_id', 'L2')->firstOrFail();
        // Owner, 15 Dec: someone outside the areas is marked but still called.
        $this->assertSame(['new', true], [$out->status, $out->outside]);
        $this->assertSame(2, AppNotification::where('user_id', $this->cx->id)->count());
        $this->assertArrayHasKey('last_at', AppSetting::get('lead_ads'));
    }

    public function test_a_missing_permission_is_shown_in_bangla(): void
    {
        Http::fake(['graph.test/*' => Http::response(['error' => ['message' => '(#200) Requires leads_retrieval permission', 'code' => 200]], 403)]);

        $r = app(LeadAds::class)->pull();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('leads_retrieval', $r['error']);
        $this->assertStringContainsString('leads_retrieval', AppSetting::get('lead_ads')['error']);
    }

    public function test_the_leadgen_webhook_brings_the_lead_at_once(): void
    {
        Http::fake(['graph.test/L9*' => Http::response($this->lead('L9', 'Gulshan 2'))]);
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '1482964881559150', 'changes' => [
            ['field' => 'leadgen', 'value' => ['leadgen_id' => 'L9', 'form_id' => 'F1', 'page_id' => '1482964881559150']],
        ]]]]);

        $this->call('POST', '/api/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk();

        $this->assertSame('new', FormLead::where('meta_lead_id', 'L9')->value('status'));
    }

    public function test_customer_experience_works_the_list_and_area_managers_cannot_open_it(): void
    {
        app(LeadAds::class)->store($this->lead('L1', 'বনানী'));
        $lead = FormLead::firstOrFail();

        $this->actingAs($this->cx);
        Livewire::test(ManageFormLeads::class)->assertOk()->assertSee('রাকিব হাসান')
            ->callTableAction('update', $lead, ['status' => 'interested', 'follow_up_on' => '2026-12-21', 'note' => 'রবিবার থেকে চান'])
            ->assertHasNoTableActionErrors();
        $lead->refresh();
        $this->assertSame(['interested', 'রবিবার থেকে চান', $this->cx->id], [$lead->status, $lead->note, $lead->handled_by]);
        $this->assertNotNull($lead->called_at);

        $manager = User::factory()->create();
        $manager->assignRole(Roles::SHAHIDAR);
        $this->actingAs($manager)->get('/admin/ad-leads')->assertForbidden();
    }

    public function test_a_pasted_short_user_token_is_made_long_lived_before_taking_the_page_token(): void
    {
        config(['services.messenger.app_id' => 'app1', 'services.messenger.app_secret' => 'sec', 'services.messenger.graph' => 'https://graph.test/v21.0']);
        Http::fake([
            'graph.test/v21.0/me?*' => Http::response(['id' => '99', 'name' => 'Owner']),
            'graph.test/v21.0/oauth/access_token*' => Http::response(['access_token' => 'LONG']),
            'graph.test/v21.0/me/accounts*' => Http::response(['data' => [['id' => Graph::PAGE_ID, 'name' => 'Dawat', 'access_token' => 'PAGE-FOREVER']]]),
        ]);

        $check = Graph::checkToken('SHORT');

        $this->assertTrue($check['ok']);
        $this->assertSame('PAGE-FOREVER', $check['token']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'me/accounts') && str_contains($r->url(), 'access_token=LONG'));
    }

    public function test_an_expired_token_tells_the_admin_to_reconnect(): void
    {
        config(['services.messenger.graph' => 'https://graph.test/v21.0']);
        Graph::savePageToken('OLD');
        Http::fake(['*' => Http::response(['error' => ['message' => 'Error validating access token: Session has expired on Monday', 'code' => 190]], 400)]);

        $r = app(LeadAds::class)->pull();

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('ফেসবুক দিয়ে আবার যুক্ত করুন', $r['error']);
    }

    public function test_meta_underscores_in_choice_answers_become_spaces(): void
    {
        app(LeadAds::class)->store(['id' => 'L-under', 'field_data' => [
            ['name' => 'full_name', 'values' => ['Fahad']],
            ['name' => 'phone_number', 'values' => ['+8801703393683']],
            ['name' => 'আপনার_অফিস_কোন_এলাকায়?', 'values' => ['গুলশান_১_/_২']],
            ['name' => 'অফিস_থেকে_কতজন_খেতে_চান?', 'values' => ['২–৫_জন']],
        ]]);

        $l = FormLead::where('meta_lead_id', 'L-under')->firstOrFail();
        $this->assertSame('গুলশান ১ / ২', $l->area);
        $this->assertSame('২–৫ জন', $l->people);
        $this->assertFalse($l->outside);
    }

    /** F198 (owner, 15 Dec): a lead who agreed becomes a customer in one go. */
    public function test_a_lead_becomes_a_customer_with_what_it_already_gave(): void
    {
        Bus::fake();
        $area = Area::factory()->create(['name' => 'জোয়ার সাহারা', 'slug' => 'joar-sahara', 'for_customers' => true]);
        $office = Company::create(['name' => 'Monoputo IT', 'address' => 'কনফিডেন্স টাওয়ার', 'area_id' => $area->id, 'contact_user_id' => User::factory()->create()->id]);
        app(LeadAds::class)->store($this->lead('L1', 'জোয়ার সাহারা'));
        $lead = FormLead::firstOrFail();
        $lead->forceFill(['note' => 'মাছ খান না', 'start_when' => 'রবিবার থেকে'])->save();

        $this->actingAs($this->cx);
        Livewire::test(ManageFormLeads::class)
            ->mountTableAction('makeCustomer', $lead)
            ->assertTableActionDataSet([
                'phone' => '01812345678', 'name' => 'রাকিব হাসান', 'area_id' => $area->id, 'company_id' => $office->id,
            ])
            ->setTableActionData(['address' => 'কনফিডেন্স টাওয়ার, লেভেল ৭', 'meal_slots' => ['lunch'], 'plates' => 1])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $customer = Customer::sole();
        $this->assertSame(['ad_lead', $area->id, $office->id, 'কনফিডেন্স টাওয়ার, লেভেল ৭'], [$customer->source, $customer->area_id, $customer->company_id, $customer->address]);
        $this->assertStringContainsString('মাছ খান না', $customer->note);
        $this->assertStringContainsString('রবিবার থেকে', $customer->note);
        $this->assertSame('01812345678', $customer->user->phone);
        $lead->refresh();
        $this->assertSame(['customer', $customer->user_id, $this->cx->id], [$lead->status, $lead->user_id, $lead->handled_by]);
        Bus::assertDispatched(SendCustomerWelcome::class);

        // The same number again: no second customer, the lead is just linked.
        app(LeadAds::class)->store($this->lead('L2', 'বনানী'));
        $again = FormLead::where('meta_lead_id', 'L2')->firstOrFail();
        // F203: already a customer, so hidden by default — shown when the filter is cleared.
        Livewire::test(ManageFormLeads::class)->assertCanNotSeeTableRecords([$again])
            ->filterTable('became_customer', null)->callTableAction('makeCustomer', $again, ['address' => 'x', 'meal_slots' => ['lunch'], 'plates' => 1, 'area_id' => $area->id]);
        $this->assertSame(1, Customer::count());
        $this->assertSame(['customer', $customer->user_id], [$again->fresh()->status, $again->fresh()->user_id]);
    }

    public function test_a_broad_area_answer_is_left_to_the_person(): void
    {
        Area::factory()->create(['name' => 'উত্তর জোয়ার', 'for_customers' => true]);
        Area::factory()->create(['name' => 'দক্ষিণ জোয়ার', 'for_customers' => true]);
        $one = Area::factory()->create(['name' => 'পূর্ব কাকলি', 'for_customers' => true]);

        $this->assertNull((new FormLead(['area' => 'জোয়ার']))->guessAreaId());
        $this->assertSame($one->id, (new FormLead(['area' => 'কাকলি']))->guessAreaId());
        $this->assertSame($one->id, (new FormLead(['area' => 'পূর্ব কাকলি, অফিস']))->guessAreaId());
        $this->assertNull((new FormLead(['area' => '']))->guessAreaId());
    }

    public function test_leads_who_are_customers_now_leave_the_list_by_default(): void
    {
        $leads = app(LeadAds::class);
        foreach (['L1' => '01812345671', 'L2' => '01812345672', 'L3' => '01812345673', 'L4' => '01812345674'] as $id => $phone) {
            $leads->store($this->lead($id, 'বনানী', $phone));
        }
        $l = fn (string $id) => FormLead::where('meta_lead_id', $id)->firstOrFail();
        // L1 joined another way (app or call list) — the lead was never marked; L3 joined and stopped.
        Customer::factory()->for(User::factory()->create(['phone' => '01812345671']))->create();
        Customer::factory()->for(User::factory()->create(['phone' => '01812345673']))->create(['status' => CustomerStatus::Stopped]);
        $l('L4')->forceFill(['phone' => null])->save();

        $this->actingAs($this->cx);
        Livewire::test(ManageFormLeads::class)
            ->assertCanSeeTableRecords([$l('L2'), $l('L3'), $l('L4')])
            ->assertCanNotSeeTableRecords([$l('L1')])
            ->filterTable('became_customer', true)
            ->assertCanSeeTableRecords([$l('L1')])
            ->assertCanNotSeeTableRecords([$l('L2'), $l('L3'), $l('L4')]);
    }
}
