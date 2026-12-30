<?php

namespace Tests\Feature\Messenger;

use App\Filament\Resources\MessengerThreads\Pages\ManageMessengerThreads;
use App\Jobs\AnswerMessenger;
use App\Models\Area;
use App\Models\MessengerThread;
use App\Models\User;
use App\Services\Messenger\Agent;
use App\Services\Messenger\Graph;
use App\Services\Messenger\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/** F255 (owner, 30 Dec): the same bot on the bot's own WhatsApp number (Cloud API). */
class WhatsAppBotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.messenger.app_secret' => 'test-secret',
            'services.messenger.page_token' => 'page-token',
            'services.messenger.graph' => 'https://graph.test',
            'services.whatsapp.token' => 'wa-token',
            'services.whatsapp.phone_number_id' => '555',
            'services.whatsapp.verify_token' => 'wa-verify',
            'services.whatsapp.graph' => 'https://graph.test',
            'services.ai.anthropic_key' => 'ai-key',
        ]);
        Graph::setBot(true);
        WhatsApp::setOn(true);
        User::factory()->admin()->create(['name' => 'মালিক']);
        Area::where('slug', 'jatrabari')->first() ?? Area::factory()->create(['name' => 'যাত্রাবাড়ী', 'slug' => 'jatrabari']);
    }

    private function hook(array $messages, array $statuses = []): TestResponse
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '555'],
            'contacts' => [['wa_id' => '8801712345678', 'profile' => ['name' => 'Rina']]],
            'messages' => $messages, 'statuses' => $statuses,
        ]]]]]]);

        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], $body);
    }

    public function test_meta_verifies_the_url_only_with_our_token(): void
    {
        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wa-verify&hub_challenge=42')->assertOk()->assertSee('42');
        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=nope&hub_challenge=42')->assertForbidden();
    }

    public function test_a_whatsapp_message_is_kept_once_with_her_number_and_the_bot_answers_on_whatsapp(): void
    {
        Queue::fake();
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertForbidden();

        $msg = ['from' => '8801712345678', 'id' => 'wamid.1', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'office lunch koto?']];
        $this->hook([$msg])->assertOk();
        $this->hook([$msg])->assertOk(); // Meta repeats itself
        $t = MessengerThread::where('channel', 'whatsapp')->firstOrFail();
        $this->assertSame(['8801712345678', 'Rina', '01712345678'], [$t->psid, $t->name, $t->facts['phone']]);
        $this->assertSame(1, $t->messages()->count());
        Queue::assertPushed(AnswerMessenger::class, 1);

        // the bot's reply goes to WhatsApp, not Messenger; the AI is told her number is known
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.out']]]),
            'api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'answer', 'input' => [
                'replies' => ['jee, prothi plate 120 taka 😊'], 'name' => null, 'phone' => null, 'area_id' => null, 'area_text' => null, 'area_name_bn' => null, 'area_place' => null, 'home_address' => null, 'cook' => false, 'customer' => true,
                'plates' => null, 'send_pin_link' => false, 'wants_call' => false, 'call_reason' => null, 'needs_human' => false, 'human_reason' => null,
            ]]]]),
        ]);
        app(Agent::class)->answer($t->fresh());
        $sent = collect(Http::recorded())->map(fn ($p) => $p[0]);
        $wa = $sent->first(fn (Request $r) => str_contains($r->url(), '/555/messages') && ($r['type'] ?? null) === 'text');
        $this->assertNotNull($wa);
        $this->assertSame(['8801712345678', 'jee, prothi plate 120 taka 😊'], [$wa['to'], $wa['text']['body']]);
        $this->assertTrue($sent->contains(fn (Request $r) => ($r['status'] ?? null) === 'read' && $r['message_id'] === 'wamid.1'));
        $this->assertFalse($sent->contains(fn (Request $r) => str_contains($r->url(), '/me/messages')));
        $ai = $sent->first(fn (Request $r) => str_contains($r->url(), 'anthropic'));
        $this->assertStringContainsString('01712345678', json_encode($ai->data(), JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($t->fresh()->last_out_at);
    }

    public function test_a_shared_location_and_a_failed_delivery_are_kept(): void
    {
        Queue::fake();
        $this->hook([['from' => '8801712345678', 'id' => 'wamid.2', 'timestamp' => '1', 'type' => 'location', 'location' => ['latitude' => 23.78, 'longitude' => 90.42]]])->assertOk();
        $t = MessengerThread::where('channel', 'whatsapp')->firstOrFail();
        $this->assertSame(23.78, $t->messages()->first()->attachments[0]['payload']['coordinates']['lat']);

        $this->hook([], [['id' => 'wamid.out', 'status' => 'failed', 'recipient_id' => '8801712345678', 'errors' => [['title' => 'Re-engagement message']]]])->assertOk();
        $this->assertStringContainsString('Re-engagement', $t->fresh()->send_error);
    }

    /** Owner (30 Dec): ready but off — nothing is kept or sent until an admin turns it on. */
    public function test_off_by_default_nothing_is_kept_or_sent(): void
    {
        Queue::fake();
        DB::table('app_settings')->where('key', 'whatsapp_bot')->delete();
        Cache::flush();
        $this->assertFalse(WhatsApp::on());
        $this->hook([['from' => '8801712345678', 'id' => 'wamid.9', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'hi']]])->assertOk();
        $this->assertSame(0, MessengerThread::where('channel', 'whatsapp')->count());
        Queue::assertNothingPushed();
        $this->assertSame('WhatsApp বট বন্ধ আছে', app(WhatsApp::class)->send('8801712345678', 'x'));

        $this->actingAs(User::where('name', 'মালিক')->first());
        Livewire::test(ManageMessengerThreads::class)->callAction('whatsapp');
        $this->assertTrue(WhatsApp::on());
    }
}
