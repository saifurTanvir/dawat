<?php

namespace Tests\Feature\Ads;

use App\Filament\Resources\MessengerThreads\Pages\ManageMessengerThreads;
use App\Filament\Widgets\BaddaAdsSummary;
use App\Models\AdLead;
use App\Models\MessengerThread;
use App\Models\User;
use App\Services\Ads\BaddaAds;
use App\Services\Messenger\Graph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class BaddaAdsReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-21 18:00:00', 'Asia/Dhaka'));
        config(['services.messenger.app_secret' => 'test-secret', 'services.messenger.page_token' => 'page-token', 'services.messenger.graph' => 'https://graph.test']);
        Queue::fake();
    }

    private function hook(array $messaging): void
    {
        $body = json_encode(['object' => 'page', 'entry' => [['id' => 'PAGE', 'messaging' => $messaging]]]);
        $this->call('POST', '/api/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk();
    }

    public function test_ad_chats_whatsapp_and_comments_are_counted_per_ad(): void
    {
        Http::fake(['graph.test/*' => Http::response(['first_name' => 'Rina'])]);
        // A customer-ad chat known by its ad id (referral), answered by the bot.
        $this->hook([['sender' => ['id' => 'P1'], 'recipient' => ['id' => 'PAGE'], 'timestamp' => 1,
            'message' => ['mid' => 'm1', 'text' => 'khabar nite chai'], 'referral' => ['source' => 'ADS', 'ad_id' => BaddaAds::ADS['customer']['ad_id']]]]);
        $t1 = MessengerThread::where('psid', 'P1')->first();
        $this->assertSame(BaddaAds::ADS['customer']['ad_id'], $t1->facts['ad_id']);
        $t1->messages()->create(['direction' => 'out', 'by' => 'bot', 'text' => 'ji']);

        // An area-manager chat known only by the ad's greeting (Meta's message from the page); not answered yet.
        $t2 = MessengerThread::create(['psid' => 'P2', 'name' => 'Karim', 'last_in_at' => now()]);
        $t2->messages()->create(['direction' => 'out', 'by' => 'page', 'text' => 'আসসালামু আলাইকুম 🙏 এলাকা ম্যানেজার হতে আগ্রহের জন্য ধন্যবাদ!']);
        $t2->messages()->create(['direction' => 'in', 'by' => 'person', 'text' => 'ami korte chai']);

        // A customer-ad chat known only by the quick question the person tapped.
        $t4 = MessengerThread::create(['psid' => 'P4', 'last_in_at' => now()]);
        $t4->messages()->create(['direction' => 'in', 'by' => 'person', 'text' => 'কোন কোন এলাকায় দেন?']);
        $this->assertSame('customer', BaddaAds::kindOf($t4));

        // A cook greeting outside Badda is the other cook ad — not counted.
        $t3 = MessengerThread::create(['psid' => 'P3', 'last_in_at' => now(), 'facts' => ['area_text' => 'Mirpur 10']]);
        $t3->messages()->create(['direction' => 'out', 'by' => 'page', 'text' => 'যোগ দিতে চাইলে শুধু আপনার নাম, এলাকা']);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson('/admin-tools/ad-leads', ['leads' => [
            ['ad' => 'cook', 'phone' => '+880 1712-345678', 'name' => 'Runa', 'replied' => true],
            ['ad' => 'cook', 'phone' => '01712345678', 'replied' => true],
        ]])->assertOk();
        $this->actingAs($admin)->postJson('/admin-tools/ad-leads', ['leads' => [
            ['ad' => 'customer', 'channel' => 'comment', 'phone' => 'Sara · 4:50 pm', 'name' => 'Sara', 'replied' => false],
        ]])->assertOk();

        $r = app(BaddaAds::class)->report();
        $this->assertSame([2, 1, 1, 0], [$r['customer']['messenger'], $r['customer']['messenger_answered'], $r['customer']['comments'], $r['customer']['comments_answered']]);
        $this->assertSame([1, 0], [$r['manager']['messenger'], $r['manager']['messenger_answered']]);
        $this->assertSame([0, 1, 1], [$r['cook']['messenger'], $r['cook']['whatsapp'], $r['cook']['whatsapp_answered']]);

        $this->actingAs($admin)->get('/admin/badda-ads')->assertOk()->assertSee('বাড্ডা অ্যাডের রিপোর্ট')->assertSee('Karim')
            ->assertSee('ami korte chai')->assertSee('কী বলেছেন')->assertSee('কোন কোন এলাকায় দেন?');
        // The dashboard draws first; the widget loads right after (lazy).
        $this->actingAs($admin)->get('/admin')->assertOk();
        Livewire::withoutLazyLoading()->test(BaddaAdsSummary::class)->assertSee('বাড্ডা অ্যাড — আজকের হিসাব');
        $this->actingAs(User::factory()->cook()->create())->postJson('/admin-tools/ad-leads', ['leads' => []])->assertForbidden();

        // F95: the Messenger page can show only the Badda ad chats; reading one changes nothing for the bot.
        $ids = app(BaddaAds::class)->threadIds('manager');
        $this->assertSame([$t2->id], $ids);
        $this->assertEqualsCanonicalizing([$t1->id, $t2->id, $t4->id], app(BaddaAds::class)->threadIds());
        $before = $t2->fresh()->only(['needs_human', 'bot_off', 'paused_until', 'last_out_at']);
        $this->actingAs($admin);
        Livewire::test(ManageMessengerThreads::class)
            ->filterTable('badda_ad', 'manager')
            ->assertCanSeeTableRecords([$t2])->assertCanNotSeeTableRecords([$t1, $t3, $t4])
            ->mountTableAction('chat', $t2)->assertSee('ami korte chai');
        $this->assertSame($before, $t2->fresh()->only(['needs_human', 'bot_off', 'paused_until', 'last_out_at']));
        $this->get('/admin/badda-ads')->assertSee('Messenger-এর সব চ্যাট পড়ুন');
    }

    public function test_comments_on_the_ad_posts_are_read_with_the_page_token(): void
    {
        Http::fake([
            'graph.test/'.Graph::PAGE_ID.'/ads_posts*' => Http::response(['data' => [['id' => 'POST1', 'message' => 'নিজের এলাকায় সম্মানজনক কাজ খুঁজছেন?']]]),
            'graph.test/POST1/comments*' => Http::response(['data' => [
                ['id' => 'c9', 'from' => ['id' => 'U1', 'name' => 'Shirin'], 'message' => 'ami agrohi', 'created_time' => now()->toIso8601String(),
                    'comments' => ['data' => [['from' => ['id' => Graph::PAGE_ID]]]]],
            ]]),
        ]);
        $this->artisan('ads:sync-comments')->assertSuccessful();
        $lead = AdLead::where('key', 'c9')->first();
        $this->assertSame('manager', $lead->ad);
        $this->assertNotNull($lead->replied_at);
    }

    public function test_office_lunch_ad_comes_first_with_today_above_total(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Dhaka'));
        $make = function (string $psid, string $at, ?string $adId, ?string $asked) {
            $when = Carbon::parse($at, 'Asia/Dhaka')->utc();
            $t = MessengerThread::create(['psid' => $psid, 'last_in_at' => $when, 'facts' => $adId ? ['ad_id' => $adId] : null]);
            $t->forceFill(['created_at' => $when])->save();
            if ($asked) {
                $t->messages()->create(['direction' => 'in', 'by' => 'person', 'text' => $asked]);
            }

            return $t;
        };
        $today = $make('O1', '2026-12-01 10:00', BaddaAds::ADS['office']['ad_id'], 'hi');
        $last = $make('O2', '2026-11-30 23:40', null, 'অফিসে প্রথম লাঞ্চ কীভাবে পাব?');
        $old = $make('C1', '2026-11-25 13:00', null, 'দাম কত?'); // before the office ad: still the customer ad

        $this->assertSame('customer', BaddaAds::kindOf($today)); // the bot talks to them as customers
        $this->assertSame('customer', BaddaAds::kindOf($old));

        $r = app(BaddaAds::class)->daily();
        $this->assertSame(['office', 'customer', 'cook', 'manager'], array_keys($r));
        $this->assertSame([1, 2], [$r['office']['today']['messenger'], $r['office']['total']['messenger']]);
        $this->assertSame([0, 1], [$r['customer']['today']['messenger'], $r['customer']['total']['messenger']]);

        $html = $this->actingAs(User::factory()->admin()->create())->get('/admin/badda-ads')->assertOk()
            ->assertSeeInOrder(['অফিস লাঞ্চ ট্রায়াল অ্যাড', 'আজ', 'মোট (অ্যাড চালুর পর থেকে)', 'গ্রাহক অ্যাড', 'গৃহিণী অ্যাড']);
        Livewire::withoutLazyLoading()->test(BaddaAdsSummary::class)->assertSee('আজ ১ জন · মোট ২');
    }
}
