<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\CallRequests\Pages\ManageCallRequests;
use App\Models\CallRequest;
use App\Models\MessengerThread;
use App\Models\User;
use App\Services\Ads\BaddaAds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** F128: the office-lunch trial's people on "যোগাযোগ করতে হবে", under their own filter that is on by default. */
class CallListCampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_office_ad_people_from_messenger_and_whatsapp_are_in_the_campaign_shown_first(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        // Messenger: a chat from the office ad (its ad id) leaves a number.
        $thread = MessengerThread::create(['psid' => 'O1', 'last_in_at' => now(), 'facts' => ['ad_id' => BaddaAds::ADS['office']['ad_id']]]);
        $fromMessenger = CallRequest::create(['phone' => '01711111111', 'reason' => 'নতুন গ্রাহক — অফিস, গুলশান লিংক রোড', 'source' => 'messenger', 'messenger_thread_id' => $thread->id]);

        // WhatsApp: noted as an office-ad lead, then put on the list (and the other way round).
        $this->postJson('/admin-tools/ad-leads', ['leads' => [['ad' => 'office', 'phone' => '+880 1722-222222', 'replied' => true]]])->assertOk();
        $fromWhatsApp = CallRequest::create(['phone' => '01722222222', 'reason' => 'নতুন গ্রাহক — ঠিকানা: মেরুল', 'source' => 'whatsapp']);
        $later = CallRequest::create(['phone' => '01733333333', 'reason' => 'অফিসের জন্য কথা বলতে চান', 'source' => 'whatsapp']);
        $this->postJson('/admin-tools/ad-leads', ['leads' => [['ad' => 'office', 'phone' => '01733333333', 'replied' => true]]])->assertOk();

        // Someone else (a cook) stays out of it.
        $other = CallRequest::create(['phone' => '01744444444', 'reason' => 'রান্নাঘর নিয়ে প্রশ্ন, মধ্য বাড্ডা', 'source' => 'whatsapp']);

        $this->assertSame(['office_trial', 'office_trial', 'office_trial', null],
            [$fromMessenger->fresh()->campaign, $fromWhatsApp->fresh()->campaign, $later->fresh()->campaign, $other->fresh()->campaign]);
        $this->assertTrue($later->fresh()->in_badda);

        // The page opens on the campaign; clearing the filter shows everyone.
        Livewire::test(ManageCallRequests::class)
            ->assertSee('অফিসে প্রথম লাঞ্চ — ২০ অফিস (বাড্ডা)')
            ->assertCanSeeTableRecords([$fromMessenger, $fromWhatsApp, $later])->assertCanNotSeeTableRecords([$other])
            ->removeTableFilter('campaign')->assertCanSeeTableRecords([$other]);

        // Added by hand into the campaign.
        Livewire::test(ManageCallRequests::class)
            ->callAction('create', ['phone' => '01755555555', 'name' => 'রিফাত', 'reason' => 'অফিসে ৮ জন, একজন খেয়ে দেখবেন', 'source' => 'call', 'campaign' => 'office_trial'])
            ->assertHasNoActionErrors();
        $this->assertSame('office_trial', CallRequest::where('phone', '01755555555')->value('campaign'));
        $this->getJson('/admin-tools/call-list')->assertOk()->assertJsonFragment(['campaign' => 'office_trial']);
    }
}
