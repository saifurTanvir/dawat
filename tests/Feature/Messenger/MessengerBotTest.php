<?php

namespace Tests\Feature\Messenger;

use App\Enums\KitchenStatus;
use App\Filament\Resources\BotFacts\Pages\ManageBotFacts;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Filament\Resources\MessengerThreads\MessengerThreadResource;
use App\Filament\Resources\MessengerThreads\Pages\ManageMessengerThreads;
use App\Jobs\AnswerMessenger;
use App\Models\AppNotification;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\BotFact;
use App\Models\CallRequest;
use App\Models\Kitchen;
use App\Models\MessengerThread;
use App\Models\OpsHeartbeat;
use App\Models\PinLink;
use App\Models\Post;
use App\Models\User;
use App\Services\Admin\CallOnboarding;
use App\Services\Geo\FocusSplit;
use App\Services\Messenger\Agent;
use App\Services\Messenger\Backfill;
use App\Services\Messenger\Brain;
use App\Services\Messenger\Graph;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F80: Messenger answered by the server through Meta's webhook. */
class MessengerBotTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.messenger.app_secret' => 'test-secret',
            'services.messenger.page_token' => 'page-token',
            'services.messenger.graph' => 'https://graph.test',
            'services.ai.anthropic_key' => 'ai-key',
            'dawat.pins.ask_by_bot' => true, // the older pin flows; F103 turns them off by default
        ]);
        Graph::setBot(true);
        User::factory()->admin()->create(['name' => 'মালিক']);
        $this->area = Area::where('slug', 'jatrabari')->first() ?? Area::factory()->create(['name' => 'যাত্রাবাড়ী', 'slug' => 'jatrabari']);
    }

    private function hook(array $messaging): TestResponse
    {
        $body = json_encode(['object' => 'page', 'entry' => [['id' => 'PAGE', 'messaging' => $messaging]]]);

        return $this->call('POST', '/api/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], $body);
    }

    private function text(string $psid, string $text, string $mid): array
    {
        return ['sender' => ['id' => $psid], 'recipient' => ['id' => 'PAGE'], 'timestamp' => 1, 'message' => ['mid' => $mid, 'text' => $text]];
    }

    /** Fakes Meta and Claude; Claude answers with these facts. */
    private function fake(array $answer): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/*' => Http::response(['first_name' => 'Rina', 'last_name' => 'Akter', 'message_id' => 'm']),
            'api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'answer', 'input' => $answer + [
                'replies' => ['dhonnobad apu 😊'], 'name' => null, 'phone' => null, 'area_id' => null, 'area_text' => null, 'area_name_bn' => null, 'area_place' => null, 'home_address' => null, 'cook' => false, 'customer' => false,
                'plates' => null, 'send_pin_link' => false, 'wants_call' => false, 'call_reason' => null, 'needs_human' => false, 'human_reason' => null,
            ]]]]),
        ]);
    }

    /** @return list<string> texts sent to Messenger */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), '/me/messages') && isset($r['message']['text']))
            ->map(fn (Request $r) => $r['message']['text'])->values()->all();
    }

    private function answer(string $psid): MessengerThread
    {
        $t = MessengerThread::where('psid', $psid)->firstOrFail();
        app(Agent::class)->answer($t);

        return $t->fresh();
    }

    public function test_meta_can_verify_the_url_only_with_our_token(): void
    {
        $token = Graph::verifyToken();
        $this->get('/api/webhooks/messenger?hub.mode=subscribe&hub.verify_token='.$token.'&hub.challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get('/api/webhooks/messenger?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();
    }

    public function test_unsigned_posts_are_refused_and_signed_messages_are_kept_once_and_answered(): void
    {
        Queue::fake();
        $this->fake([]);
        $body = json_encode(['entry' => [['messaging' => [$this->text('P1', 'hi', 'mid.1')]]]]);
        $this->call('POST', '/api/webhooks/messenger', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'], $body)->assertForbidden();
        $this->assertSame(0, MessengerThread::count());

        $this->hook([$this->text('P1', 'ami join korte chai', 'mid.1')])->assertOk();
        $this->hook([$this->text('P1', 'ami join korte chai', 'mid.1')])->assertOk(); // Meta retried
        $t = MessengerThread::where('psid', 'P1')->firstOrFail();
        $this->assertSame('Rina Akter', $t->name);
        $this->assertSame(1, $t->messages()->count());
        Queue::assertPushed(AnswerMessenger::class, 1);

        Graph::setBot(false);
        $this->hook([$this->text('P1', 'ki holo', 'mid.2')])->assertOk();
        Queue::assertPushed(AnswerMessenger::class, 1); // kept, not answered
        $this->assertSame(2, $t->messages()->count());
    }

    public function test_name_area_and_number_add_and_approve_her_and_she_alone_gets_her_pin_link(): void
    {
        Queue::fake();
        $this->hook([$this->text('P2', 'Rina, jatrabari, 01711-223344', 'mid.a')]);
        $this->fake(['name' => 'Rina', 'phone' => '01711-223344', 'area_id' => $this->area->id, 'area_text' => 'Jatrabari', 'cook' => true]);

        $t = $this->answer('P2');

        $kitchen = Kitchen::firstOrFail();
        $this->assertSame($kitchen->id, $t->kitchen_id);
        $this->assertSame(KitchenStatus::Approved, $kitchen->status);
        $this->assertSame('01711223344', $kitchen->user->phone);
        $this->assertSame($this->area->id, $kitchen->area_id);
        $texts = $this->sent();
        $this->assertStringContainsString('Jatrabari e add kore approve kore dilam', $texts[0]);
        $this->assertTrue(collect($texts)->contains(fn ($x) => str_contains($x, '/pin/')));
        $this->assertTrue(collect($texts)->contains(fn ($x) => str_contains($x, 'shuru te dine 1 plate')));
        $this->assertSame(count($texts), $t->messages()->where('by', 'bot')->count());
        $this->assertSame('messenger', OpsHeartbeat::latest('id')->first()->channel);

        // Her answer about plates is saved.
        $this->hook([$this->text('P2', '2 plate', 'mid.b')]);
        $this->fake(['plates' => 2]);
        $this->answer('P2');
        $this->assertSame(2, $kitchen->fresh()->daily_plates);
        $this->assertSame(1, Kitchen::count());
    }

    public function test_a_number_that_already_has_a_kitchen_is_left_for_an_admin(): void
    {
        $old = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->hook([$this->text('P3', 'hi', 'mid.c')]);
        $this->fake(['name' => 'Sima', 'phone' => $old->user->phone, 'area_id' => $this->area->id, 'cook' => true]);

        $t = $this->answer('P3');

        $this->assertSame(1, Kitchen::count());
        $this->assertNull($t->kitchen_id);
        $this->assertTrue($t->needs_human);
        $this->assertFalse(collect($this->sent())->contains(fn ($x) => str_contains($x, '/pin/')));
        $this->assertTrue(collect($this->sent())->contains(fn ($x) => str_contains($x, 'age thekei Dawat e join kora ache')));
    }

    public function test_chats_from_before_the_webhook_are_brought_in_and_waiting_ones_found(): void
    {
        MessengerThread::create(['psid' => 'KNOWN', 'name' => 'Already']);
        $t0 = now()->subHours(3);
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/me?*' => Http::response(['id' => 'PAGE']),
            'graph.test/me/conversations*' => Http::response(['data' => [
                ['updated_time' => $t0->toIso8601String(), 'participants' => ['data' => [['id' => 'NEW1', 'name' => 'Rina Akter'], ['id' => 'PAGE', 'name' => 'Dawat']]],
                    'messages' => ['data' => [
                        ['id' => 'm_3', 'message' => 'Rina, jatrabari', 'from' => ['id' => 'NEW1'], 'created_time' => $t0->copy()->addMinutes(5)->toIso8601String()],
                        ['id' => 'm_2', 'message' => 'আসসালামু আলাইকুম! দাওয়াতে স্বাগতম', 'from' => ['id' => 'PAGE'], 'created_time' => $t0->copy()->addSeconds(3)->toIso8601String()],
                        ['id' => 'm_1', 'message' => 'kivabe join korbo', 'from' => ['id' => 'NEW1'], 'created_time' => $t0->toIso8601String()],
                    ]]],
                ['updated_time' => $t0->toIso8601String(), 'participants' => ['data' => [['id' => 'NEW2', 'name' => 'Sima'], ['id' => 'PAGE']]],
                    'messages' => ['data' => [
                        ['id' => 'm_5', 'message' => 'nam ar elaka likhe din', 'from' => ['id' => 'PAGE'], 'created_time' => $t0->copy()->addHour()->toIso8601String()],
                        ['id' => 'm_4', 'message' => 'hi', 'from' => ['id' => 'NEW2'], 'created_time' => $t0->toIso8601String()],
                    ]]],
                ['updated_time' => $t0->toIso8601String(), 'participants' => ['data' => [['id' => 'KNOWN'], ['id' => 'PAGE']]], 'messages' => ['data' => [['id' => 'm_9', 'message' => 'x', 'from' => ['id' => 'KNOWN'], 'created_time' => $t0->toIso8601String()]]]],
                ['updated_time' => now()->subDays(2)->toIso8601String(), 'participants' => ['data' => [['id' => 'OLD'], ['id' => 'PAGE']]], 'messages' => ['data' => []]],
            ]]),
        ]);

        $r = app(Backfill::class)->run();

        $this->assertSame(['added' => 2, 'waiting' => 1, 'error' => null], $r);
        $new1 = MessengerThread::where('psid', 'NEW1')->firstOrFail();
        $this->assertSame('Rina Akter', $new1->name);
        $this->assertSame(['kivabe join korbo', 'আসসালামু আলাইকুম! দাওয়াতে স্বাগতম', 'Rina, jatrabari'], $new1->messages()->orderBy('id')->pluck('text')->all());
        $this->assertTrue(MessengerThread::query()->answerable()->whereKey($new1->id)->exists()); // the greeting is not an answer
        $this->assertFalse(MessengerThread::query()->answerable()->where('psid', 'NEW2')->exists());
        $this->assertSame(0, MessengerThread::where('psid', 'KNOWN')->firstOrFail()->messages()->count());
        $this->assertFalse(MessengerThread::where('psid', 'OLD')->exists());
    }

    public function test_a_person_meta_will_not_deliver_to_is_not_counted_as_waiting_or_as_a_bot_fault(): void
    {
        Queue::fake();
        $this->fake([]);
        $this->hook([$this->text('GONE', 'bujhlam na', 'mid.g1')])->assertOk();
        $gone = MessengerThread::where('psid', 'GONE')->firstOrFail();
        $gone->forceFill(['last_in_at' => now()->subMinutes(30), 'send_error' => "Meta: (#551) This person isn't available right now."])->save();
        $other = MessengerThread::create(['psid' => 'SLOW', 'last_in_at' => now()->subMinutes(30), 'send_error' => 'Meta: (#2) Service temporarily unavailable']);

        $this->assertFalse(MessengerThread::query()->answerable()->whereKey($gone->id)->exists());
        $this->assertTrue(MessengerThread::query()->answerable()->whereKey($other->id)->exists()); // a passing error still counts
        $this->assertTrue($gone->unreachable());

        $other->delete();
        $this->artisan('messenger:heartbeat')->assertSuccessful();
        $beat = OpsHeartbeat::where('channel', 'messenger')->latest('id')->firstOrFail();
        $this->assertSame(0, (int) $beat->pending);
        $this->assertFalse((bool) $beat->problem);

        $this->hook([$this->text('GONE', 'ekhon bolen', 'mid.g2')])->assertOk(); // she wrote again: try her again
        $this->assertNull($gone->fresh()->send_error);
        $this->assertSame(2, Queue::pushed(AnswerMessenger::class)->count());
    }

    public function test_an_admin_can_save_a_new_page_token_from_the_panel(): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/me/accounts*' => Http::response(['data' => [['id' => Graph::PAGE_ID, 'name' => 'দাওয়াত', 'access_token' => 'page-of-user']]]),
            'graph.test/me?*' => Http::sequence()
                ->push(['error' => ['message' => 'Invalid OAuth access token']], 400)
                ->push(['id' => Graph::PAGE_ID, 'name' => 'দাওয়াত', 'metadata' => ['type' => 'page']])
                ->push(['id' => 'USER1', 'name' => 'Saifur', 'metadata' => ['type' => 'user']]),
        ]);
        $this->actingAs(User::role(Roles::ADMIN)->first());

        Livewire::test(ManageMessengerThreads::class)->callAction('token', ['token' => 'bad']);
        $this->assertSame('page-token', Graph::pageToken());

        Livewire::test(ManageMessengerThreads::class)->callAction('token', ['token' => ' new-token ']);
        $this->assertSame('new-token', Graph::pageToken());
        $this->assertStringNotContainsString('new-token', json_encode(AppSetting::find('messenger')->value));
    }

    public function test_answer_now_answers_waiting_chats_and_the_queued_job_does_not_repeat_it(): void
    {
        Queue::fake();
        $this->hook([$this->text('PN', 'join korte chai', 'mid.n1')]);
        $t = MessengerThread::where('psid', 'PN')->firstOrFail();
        $t->forceFill(['last_in_at' => now()->subMinutes(5)])->save();
        $this->fake([]);
        $this->actingAs(User::role(Roles::ADMIN)->first());

        Livewire::test(ManageMessengerThreads::class)->callAction('answerNow');
        $this->assertSame(['dhonnobad apu 😊'], $this->sent());

        (new AnswerMessenger($t->id, (int) $t->messages()->where('direction', 'in')->max('id')))->handle(app(Agent::class));
        $this->assertSame(['dhonnobad apu 😊'], $this->sent());
    }

    public function test_flagged_chats_are_joined_to_the_kitchen_their_number_already_has(): void
    {
        $old = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->hook([$this->text('PL', 'hi', 'mid.l1')]);
        $this->fake(['name' => 'Sima', 'phone' => $old->user->phone, 'area_id' => $this->area->id, 'cook' => true]);
        $this->answer('PL');
        $this->fake([]);

        $n = app(Agent::class)->linkExisting();

        $t = MessengerThread::where('psid', 'PL')->firstOrFail();
        $this->assertSame(1, $n);
        $this->assertSame($old->id, $t->kitchen_id);
        $this->assertFalse($t->needs_human);
        $this->assertSame($old->location ? 0 : 1, collect($this->sent())->filter(fn ($x) => str_contains($x, '/pin/'))->count());
        $this->assertSame(0, app(Agent::class)->linkExisting());
    }

    public function test_cooks_without_a_pin_get_their_own_link_once_and_unknown_plates_become_one(): void
    {
        $old = Kitchen::factory()->approved()->create(['area_id' => $this->area->id, 'location' => null, 'daily_plates' => null]);
        $this->hook([$this->text('PR', 'ok', 'mid.r1')]);
        $t = MessengerThread::where('psid', 'PR')->firstOrFail();
        $t->forceFill(['facts' => ['phone' => $old->user->phone]])->save();
        $this->fake([]);

        $this->assertSame(1, app(Agent::class)->remindPins());
        $this->assertSame($old->id, $t->fresh()->kitchen_id);
        $this->assertSame(1, collect($this->sent())->filter(fn ($x) => str_contains($x, PinLink::forKitchen($old)->url()))->count());
        $this->assertSame(0, app(Agent::class)->remindPins()); // not again soon
        // Owner, 21 Nov: once every 2–3 days, not every 12 hours.
        $this->travel(30)->hours();
        $this->assertSame(0, app(Agent::class)->remindPins());
        $this->travel(31)->hours();
        $this->assertSame(1, app(Agent::class)->remindPins());
        $this->travelBack();

        $this->actingAs(User::role(Roles::ADMIN)->first());
        Livewire::test(ListKitchens::class)->callAction('defaultPlates');
        $this->assertSame(1, $old->fresh()->daily_plates);
    }

    public function test_customer_ad_chats_without_an_address_get_one_morning_nudge_with_real_dishes(): void
    {
        $badda = Area::whereIn('id', app(FocusSplit::class)->focusAreaIds())->firstOrFail();
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $badda->id]);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $badda->id, 'title' => 'ভাত, ডাল, মুরগি', 'price_paisa' => 13000, 'meal_slot' => 'lunch', 'published_at' => now()->subDay()]);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $badda->id, 'title' => 'রুটি উইথ কারি', 'price_paisa' => 8000, 'meal_slot' => 'lunch', 'published_at' => now()->subDay()]);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $badda->id, 'title' => 'চিকেন ফ্রাইড রাইস', 'price_paisa' => 12000, 'meal_slot' => 'lunch', 'published_at' => now()->subDay()]);
        $this->fake([]);
        $this->hook([$this->text('PC', 'দাম কত?', 'mid.c1')]);
        $t = MessengerThread::where('psid', 'PC')->firstOrFail();
        $t->messages()->create(['direction' => 'out', 'by' => 'bot', 'text' => 'ek plate 130 taka']);
        $t->forceFill(['last_in_at' => now()->subHours(5)])->save();
        Http::swap(new HttpFactory);
        Http::fake(['graph.test/*' => Http::response(['message_id' => 'm'])]);

        // F180: one plate carries its own trip, ৳100 at least.
        $this->assertStringContainsString('ভাত, ডাল, মুরগি — 230 taka', Brain::customerMenu() ?: 'none');
        $this->assertSame(1, app(Agent::class)->customerFollowUps());
        $sent = implode(' ', $this->sent());
        $this->assertStringContainsString('mobile number', $sent);
        $this->assertStringContainsString('phone kore', $sent);
        $this->assertStringNotContainsString('dawat.cloud', $sent);
        $this->assertSame(0, app(Agent::class)->customerFollowUps()); // only once

        // Someone who already gave a number is not nudged.
        $this->hook([$this->text('PD', 'কীভাবে খাবার নেব?', 'mid.d1')]);
        $d = MessengerThread::where('psid', 'PD')->firstOrFail();
        $d->messages()->create(['direction' => 'out', 'by' => 'bot', 'text' => 'thikana din']);
        $d->forceFill(['last_in_at' => now()->subHours(5), 'facts' => ['customer' => true, 'phone' => '01822334455']])->save();
        $this->assertSame(0, app(Agent::class)->customerFollowUps());
    }

    public function test_with_pin_asks_off_she_gets_no_link_and_no_reminders(): void
    {
        config(['dawat.pins.ask_by_bot' => false]);
        $old = Kitchen::factory()->approved()->create(['area_id' => $this->area->id, 'location' => null, 'daily_plates' => null]);
        $this->hook([$this->text('PX', 'ok', 'mid.x1')]);
        MessengerThread::where('psid', 'PX')->firstOrFail()->forceFill(['facts' => ['phone' => $old->user->phone]])->save();
        $this->fake([]);

        $this->assertSame(0, app(Agent::class)->remindPins());
        $this->assertSame([], collect($this->sent())->filter(fn ($x) => str_contains($x, '/pin/'))->values()->all());
    }

    public function test_she_is_told_about_her_existing_kitchen_only_once(): void
    {
        $old = Kitchen::factory()->approved()->create(['area_id' => $this->area->id]);
        $this->hook([$this->text('P9', 'hi', 'mid.x1')]);
        $this->fake(['name' => 'Sima', 'phone' => $old->user->phone, 'area_id' => $this->area->id, 'cook' => true]);
        $this->answer('P9');

        // She writes again; the Brain still reads out the same facts.
        $this->hook([$this->text('P9', 'check korsen?', 'mid.x2')]);
        $this->fake(['name' => 'Sima', 'phone' => $old->user->phone, 'area_id' => $this->area->id, 'cook' => true, 'replies' => ['ji apu, team dekhche 😊']]);
        $t = $this->answer('P9');

        $sent = $this->sent();
        $this->assertSame(['ji apu, team dekhche 😊'], $sent);
        $this->assertSame(1, $t->messages()->where('text', 'like', '%age thekei Dawat e join kora ache%')->count());
        $this->assertSame(1, Kitchen::count());
    }

    public function test_unknown_area_is_flagged_and_a_call_request_goes_on_the_call_list(): void
    {
        $this->hook([$this->text('P4', 'Mina, Bhola, 01811223344, amake call din', 'mid.d')]);
        $this->fake(['name' => 'Mina', 'phone' => '01811223344', 'area_text' => 'Bhola', 'cook' => true, 'wants_call' => true, 'call_reason' => 'যোগ দেওয়া নিয়ে কথা']);

        $t = $this->answer('P4');

        $this->assertSame(0, Kitchen::count());
        $this->assertTrue($t->needs_human);
        $this->assertStringContainsString('Bhola', $t->human_reason);
        $call = CallRequest::firstOrFail();
        $this->assertSame('messenger', $call->source);
        $this->assertSame('01811223344', $call->phone);
    }

    public function test_a_person_answering_from_the_page_pauses_the_bot_but_our_own_echoes_do_not(): void
    {
        Queue::fake();
        $this->fake([]);
        $this->hook([$this->text('P5', 'hi', 'mid.e')]);
        $t = MessengerThread::where('psid', 'P5')->firstOrFail();
        $t->forceFill(['last_in_at' => now()->subMinutes(5)])->save();

        $echo = fn (string $mid, array $extra = []) => ['sender' => ['id' => 'PAGE'], 'recipient' => ['id' => 'P5'], 'message' => ['mid' => $mid, 'is_echo' => true, 'text' => 'ami nijei bolchi'] + $extra];
        $this->hook([$echo('mid.ours', ['metadata' => 'dawat-bot'])]);
        $this->assertTrue($t->fresh()->botMayAnswer());

        $this->hook([$echo('mid.owner')]);
        $this->assertFalse($t->fresh()->botMayAnswer());
        $this->assertSame(0, app(Agent::class)->answer($t->fresh()));
    }

    public function test_without_ai_she_still_gets_the_greeting_and_an_admin_is_asked(): void
    {
        config(['services.ai.anthropic_key' => null]);
        Http::fake(['graph.test/*' => Http::response(['message_id' => 'm']), 'api.anthropic.com/*' => Http::response([], 401)]);
        $this->hook([$this->text('P6', 'hello', 'mid.f')]);

        $t = $this->answer('P6');

        $this->assertSame(Agent::WELCOME, $this->sent());
        $this->assertTrue($t->needs_human);
    }

    public function test_replies_never_carry_outside_or_whatsapp_links(): void
    {
        $this->assertSame('dekhun', Agent::clean('dekhun wa.me/8801711'));
        $this->assertSame('ekhane: https://dawat.cloud/x', Agent::clean('ekhane: https://dawat.cloud/x https://evil.example/y'));
    }

    public function test_admins_read_and_answer_a_chat_from_the_panel_and_switch_the_bot(): void
    {
        Queue::fake();
        $this->fake([]);
        $this->hook([$this->text('P7', 'apnara ki taka den?', 'mid.g')]);
        $t = MessengerThread::where('psid', 'P7')->firstOrFail();
        $this->actingAs(User::role('admin')->first(), 'web');

        $this->get('/admin/messenger')->assertOk()->assertSee('Rina Akter');
        Livewire::test(ManageMessengerThreads::class)
            ->callTableAction('chat', $t, ['reply' => 'ji apu, shahidar cash e diye jan'])->assertHasNoTableActionErrors()
            ->callAction('toggle');
        $this->assertSame(['ji apu, shahidar cash e diye jan'], $this->sent());
        $this->assertTrue($t->fresh()->botMayAnswer()); // the bot keeps answering her next messages
        $this->assertFalse(Graph::botOn());
    }

    public function test_the_status_page_hears_from_the_bot_and_a_newer_message_takes_over_the_answer(): void
    {
        Queue::fake();
        $this->fake([]);
        $this->hook([$this->text('P8', 'hi', 'mid.h1')]);
        $this->hook([$this->text('P8', 'ami rannar kaj korte chai', 'mid.h2')]);
        $t = MessengerThread::where('psid', 'P8')->firstOrFail();
        $first = $t->messages()->min('id');

        (new AnswerMessenger($t->id, $first))->handle(app(Agent::class));
        $this->assertSame([], $this->sent()); // the newer message's job answers both

        $t->forceFill(['last_in_at' => now()->subMinutes(6)])->save();
        $this->artisan('messenger:heartbeat')->assertSuccessful();
        $beat = OpsHeartbeat::latest('id')->firstOrFail();
        $this->assertSame(1, $beat->pending);
        $this->assertTrue($beat->problem);
    }

    public function test_metas_instant_greeting_does_not_pause_the_bot_and_admins_can_answer_the_backlog(): void
    {
        Queue::fake();
        $this->fake([]);
        // The greeting can arrive before their first message reaches us.
        $this->hook([['sender' => ['id' => 'PAGE'], 'recipient' => ['id' => 'P9'], 'message' => ['mid' => 'mid.greet', 'is_echo' => true, 'text' => 'আসসালামু আলাইকুম! দাওয়াতে স্বাগতম']]]);
        $this->assertTrue(MessengerThread::where('psid', 'P9')->firstOrFail()->botMayAnswer());

        $this->hook([$this->text('P9', 'kivabe join korbo', 'mid.i')]);
        MessengerThread::where('psid', 'P9')->update(['last_in_at' => now()->subMinutes(10)]);
        Queue::fake();
        $this->actingAs(User::role('admin')->first(), 'web');
        Livewire::test(ManageMessengerThreads::class)->callAction('answerWaiting')
            ->callTableAction('botAnswer', MessengerThread::where('psid', 'P9')->first());
        Queue::assertPushed(AnswerMessenger::class, 2);
    }

    /** @return array<string, mixed> Claude's answer with these facts */
    private function aiAnswer(array $answer): array
    {
        return ['content' => [['type' => 'tool_use', 'name' => 'answer', 'input' => $answer + [
            'replies' => ['dhonnobad apu 😊'], 'name' => null, 'phone' => null, 'area_id' => null, 'area_text' => null, 'area_name_bn' => null, 'area_place' => null,
            'home_address' => null, 'cook' => false, 'customer' => false, 'plates' => null, 'send_pin_link' => false, 'wants_call' => false, 'call_reason' => null, 'needs_human' => false, 'human_reason' => null,
        ]]]];
    }

    public function test_a_busy_ai_is_tried_again_and_the_rules_are_cached(): void
    {
        Queue::fake();
        Sleep::fake();
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/*' => Http::response(['message_id' => 'm']),
            'api.anthropic.com/*' => Http::sequence()->push(['error' => ['type' => 'rate_limit_error']], 429)->push([], 529)->push($this->aiAnswer(['replies' => ['ji apu 😊']])),
        ]);
        $this->hook([$this->text('B1', 'kivabe join korbo', 'mid.b1')]);

        $t = $this->answer('B1');

        $this->assertSame(['ji apu 😊'], $this->sent());
        $this->assertFalse($t->needs_human);
        Sleep::assertSleptTimes(2);
        $ai = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_contains($r->url(), 'anthropic'));
        $this->assertSame(['type' => 'ephemeral'], $ai['system'][1]['cache_control']);
    }

    public function test_the_bot_reads_the_owners_fact_list_and_a_change_reaches_it(): void
    {
        $this->assertGreaterThan(15, BotFact::count()); // seeded from the README and the owner's answers
        $this->actingAs(User::where('name', 'মালিক')->first());
        Livewire::test(ManageBotFacts::class)->assertOk()->assertSee('অর্ডার কীভাবে আসে');

        BotFact::create(['topic' => 'নতুন ফিচার', 'body' => 'গৃহিণী এখন বিকাশে টাকা নিতে পারেন।', 'audience' => 'cook']);
        BotFact::where('topic', 'দাম')->update(['is_active' => false]);
        BotFact::where('topic', 'কবে থেকে শুরু')->first()->update(['body' => 'আগামী সপ্তাহে শুরু।']);

        Queue::fake();
        Sleep::fake();
        Http::swap(new HttpFactory);
        Http::fake(['graph.test/*' => Http::response(['message_id' => 'm']), 'api.anthropic.com/*' => Http::response($this->aiAnswer(['replies' => ['ji apu 😊']]))]);
        $this->hook([$this->text('K1', 'taka kivabe pabo', 'mid.k1')]);
        $this->answer('K1');

        $ai = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_contains($r->url(), 'anthropic'));
        $system = $ai['system'][0]['text'];
        $this->assertStringContainsString('[cooks] নতুন ফিচার: গৃহিণী এখন বিকাশে টাকা নিতে পারেন।', $system);
        $this->assertStringContainsString('কবে থেকে শুরু: আগামী সপ্তাহে শুরু।', $system); // the cached list was refreshed
        $this->assertStringNotContainsString('আলু ভাজি', $system);
        $this->assertStringNotContainsString('{{FACTS}}', $system);
    }

    public function test_flagged_chats_are_answered_again_from_the_new_facts(): void
    {
        Queue::fake();
        $this->hook([$this->text('H1', 'pitha bechte parbo?', 'mid.h1'), $this->text('H2', 'old', 'mid.h2')]);
        $recent = MessengerThread::where('psid', 'H1')->first();
        $recent->forceFill(['needs_human' => true, 'human_reason' => 'প্যাকেট খাবার', 'last_out_at' => now()])->save();
        $old = MessengerThread::where('psid', 'H2')->first();
        $old->forceFill(['needs_human' => true, 'last_in_at' => now()->subDays(8)])->save();

        $this->actingAs(User::where('name', 'মালিক')->first());
        Livewire::test(ManageMessengerThreads::class)->callAction('reanswerFlagged')->assertNotified();

        $recent->refresh();
        $this->assertFalse($recent->needs_human);
        $this->assertNotNull($recent->facts['followup_at']);
        $this->assertTrue($old->fresh()->needs_human); // outside Meta's 7 days
        Queue::assertPushed(AnswerMessenger::class, fn (AnswerMessenger $j) => $j->threadId === $recent->id && $j->force);
        Queue::assertPushed(AnswerMessenger::class, fn (AnswerMessenger $j) => $j->force); // only the recent one is forced
        $this->assertSame(1, Queue::pushed(AnswerMessenger::class, fn (AnswerMessenger $j) => $j->force)->count());

        // Chats that asked about a newly answered topic get the new answer too, flagged or not.
        $this->hook([$this->text('H3', 'ami pitha banai, bikri korte parbo?', 'mid.h3'), $this->text('H4', 'kemon achen', 'mid.h4')]);
        Livewire::test(ManageMessengerThreads::class)->callAction('reanswerFlagged', ['words' => 'পিঠা, pitha'])->assertNotified();
        $forced = Queue::pushed(AnswerMessenger::class, fn (AnswerMessenger $j) => $j->force)->pluck('threadId');
        $this->assertContains(MessengerThread::where('psid', 'H3')->value('id'), $forced);
        $this->assertNotContains(MessengerThread::where('psid', 'H4')->value('id'), $forced);
        $this->assertStringContainsString('সন্ধ্যার নাস্তারও নিয়মিত গ্রাহক', BotFact::promptText());
    }

    public function test_the_job_waits_and_retries_while_the_ai_stays_busy_and_only_then_greets(): void
    {
        Sleep::fake();
        Http::swap(new HttpFactory);
        Http::fake(['graph.test/*' => Http::response(['message_id' => 'm']), 'api.anthropic.com/*' => Http::response([], 529)]);
        Queue::fake();
        $this->hook([$this->text('B2', 'hello', 'mid.b2')]);
        $t = MessengerThread::where('psid', 'B2')->firstOrFail();

        $job = (new AnswerMessenger($t->id, (int) $t->messages()->max('id')))->withFakeQueueInteractions();
        $job->handle(app(Agent::class));
        $job->assertReleased(AnswerMessenger::BACKOFF[0]);
        $this->assertSame([], $this->sent());
        $this->assertFalse($t->fresh()->needs_human);

        // The last try falls back to the greeting and asks for a person; the 5-minute sweep tries once more.
        app(Agent::class)->answer($t->fresh(), final: true);
        $this->assertSame(Agent::WELCOME, $this->sent());
        $this->assertStringStartsWith(Agent::AI_FAILED, $t->fresh()->human_reason);
        $this->assertStringContainsString('AI 529', $t->fresh()->human_reason);
        MessengerThread::whereKey($t->id)->update(['last_in_at' => now()->subMinutes(10)]);
        $this->artisan('messenger:answer-waiting')->assertSuccessful();
        Queue::assertPushed(AnswerMessenger::class, fn ($j) => $j->threadId === $t->id && $j->force);
        $this->assertFalse($t->fresh()->needs_human);
    }

    public function test_a_place_not_in_the_list_becomes_a_new_area_and_she_is_added(): void
    {
        Queue::fake();
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/*' => Http::response(['message_id' => 'm']),
            'nominatim.openstreetmap.org/*' => Http::response([['display_name' => 'Chandina, Cumilla', 'lat' => '23.4870', 'lon' => '91.0080']]),
            'api.anthropic.com/*' => Http::response($this->aiAnswer(['name' => 'Alina', 'phone' => '01625307149', 'area_text' => 'Chandina, Comilla', 'area_name_bn' => 'চান্দিনা', 'area_place' => 'Chandina, Cumilla', 'cook' => true])),
        ]);
        $this->hook([$this->text('B3', 'Alina, Chandina Comilla, 01625307149', 'mid.b3')]);

        $t = $this->answer('B3');

        $area = Area::where('name', 'চান্দিনা')->firstOrFail();
        $this->assertSame('chandina', $area->slug);
        $this->assertSame($area->id, $t->kitchen->area_id);
        $this->assertFalse($t->needs_human);
        $this->assertStringContainsString('Chandina, Comilla e add kore approve kore dilam', $this->sent()[0]);
    }

    public function test_a_place_right_next_to_a_listed_area_joins_that_area(): void
    {
        Queue::fake();
        $c = $this->area->center;
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/*' => Http::response(['message_id' => 'm']),
            'nominatim.openstreetmap.org/*' => Http::response([['display_name' => 'x', 'lat' => (string) ($c->lat + 0.004), 'lon' => (string) $c->lng]]),
            'api.anthropic.com/*' => Http::response($this->aiAnswer(['name' => 'Mina', 'phone' => '01811223399', 'area_text' => 'Dhalpur', 'area_name_bn' => 'ধলপুর', 'area_place' => 'Dhalpur, Dhaka', 'cook' => true])),
        ]);
        $count = Area::count();
        $this->hook([$this->text('B4', 'Mina Dhalpur 01811223399', 'mid.b4')]);

        $t = $this->answer('B4');

        $this->assertSame($count, Area::count());
        $this->assertSame($this->area->id, $t->kitchen->area_id);
    }

    public function test_ok_and_stickers_get_a_smile_without_the_ai_and_an_address_is_kept(): void
    {
        Queue::fake();
        $this->hook([$this->text('B5', 'Rina, Jatrabari, 01722334455', 'mid.b5')]);
        $this->fake(['name' => 'Rina', 'phone' => '01722334455', 'area_id' => $this->area->id, 'cook' => true]);
        $t = $this->answer('B5');

        $this->hook([$this->text('B5', 'বাসা ১২, রোড ৩, ধলপুর', 'mid.b6')]);
        $this->fake(['home_address' => 'বাসা ১২, রোড ৩, ধলপুর']);
        $this->answer('B5');
        $this->assertSame('বাসা ১২, রোড ৩, ধলপুর', $t->kitchen->fresh()->pickup_address);

        $this->hook([['sender' => ['id' => 'B5'], 'recipient' => ['id' => 'PAGE'], 'message' => ['mid' => 'mid.b7', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://x/s.png', 'sticker_id' => 369239263222822]]]]]]);
        $this->hook([$this->text('B5', 'ok apu', 'mid.b8')]);
        $this->fake([]);
        $this->answer('B5');
        $this->assertSame(['😊'], $this->sent());
    }

    public function test_a_thrown_out_token_is_flagged_and_facebook_login_reconnects_the_page(): void
    {
        config(['services.messenger.app_id' => 'APP1']);
        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/me/messages*' => Http::response(['error' => ['code' => 190, 'message' => 'Error validating access token: The session has been invalidated']], 400),
        ]);
        $this->assertNotNull((new Graph)->send('PSID1', 'hi'));
        $this->assertNotNull(Graph::tokenProblem());

        $admin = User::role(Roles::ADMIN)->first();
        $this->actingAs($admin);
        Livewire::test(ManageMessengerThreads::class)->assertSee('আবার যুক্ত করুন');

        $go = $this->get('/admin-tools/messenger/connect');
        $go->assertRedirect();
        $this->assertStringContainsString('facebook.com/v21.0/dialog/oauth', $go->headers->get('Location'));
        $this->assertStringContainsString('pages_messaging', urldecode($go->headers->get('Location')));
        parse_str(parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);

        // A wrong state is refused and nothing is saved.
        $this->get('/admin-tools/messenger/connect/callback?code=C&state=wrong')->assertRedirect();
        $this->assertSame('page-token', Graph::pageToken());

        Http::swap(new HttpFactory);
        Http::fake([
            'graph.test/oauth/access_token*' => Http::sequence()->push(['access_token' => 'short-user'])->push(['access_token' => 'long-user']),
            'graph.test/me?*' => Http::response(['id' => 'USER1', 'name' => 'Saifur', 'metadata' => ['type' => 'user']]),
            // The page comes through the business portfolio, so /me/accounts is empty and the page is asked directly.
            'graph.test/me/accounts*' => Http::response(['data' => []]),
            'graph.test/'.Graph::PAGE_ID.'*' => Http::response(['id' => Graph::PAGE_ID, 'name' => 'দাওয়াত', 'access_token' => 'fresh-page-token']),
        ]);
        $this->get('/admin-tools/messenger/connect');
        $state = session('messenger_connect_state');
        $this->get('/admin-tools/messenger/connect/callback?code=C&state='.$state)->assertRedirect();
        $this->assertSame('fresh-page-token', Graph::pageToken());
        $this->assertNull(Graph::tokenProblem());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fb_exchange_token=short-user'));

        // Not for anyone else.
        $this->actingAs(User::factory()->create());
        $this->get('/admin-tools/messenger/connect')->assertForbidden();
    }

    public function test_a_customer_number_alone_reaches_the_call_list_and_a_later_address_is_added(): void
    {
        $this->hook([$this->text('PN', '01822334455', 'mid.n1')]);
        $this->fake(['phone' => '01822334455', 'customer' => true]);
        $this->answer('PN');
        $call = CallRequest::firstOrFail();
        $this->assertStringContainsString('নতুন গ্রাহক', $call->reason);
        $this->assertStringContainsString('এখনো দেননি', $call->reason);
        $this->assertSame(CallRequest::TAG_CUSTOMER, $call->tag);

        $this->hook([$this->text('PN', 'Merul Badda, DIT road', 'mid.n2')]);
        $this->fake(['phone' => '01822334455', 'home_address' => 'Merul Badda, DIT road', 'customer' => true]);
        $this->answer('PN');
        $this->assertSame(1, CallRequest::count());
        $this->assertStringContainsString('DIT road', $call->fresh()->reason);
        // F106: a Badda address makes it a Badda customer.
        $this->assertSame(CallRequest::TAG_BADDA_CUSTOMER, $call->fresh()->tag);
        $this->assertTrue($call->fresh()->in_badda);
    }

    public function test_a_customer_without_a_number_gets_a_talk_button_and_tapping_it_puts_them_on_the_call_list(): void
    {
        $this->hook([$this->text('PT', 'দাম কত?', 'mid.t1')]);
        $this->fake(['replies' => ['vat mach 90 taka', 'agrohi hole mobile number ta din'], 'customer' => true]);
        $this->answer('PT');
        $withButtons = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), '/me/messages') && isset($r['message']['quick_replies']));
        $this->assertCount(1, $withButtons); // only under the last line
        // Owner, 2 Dec: first Messenger's one-tap "send my number", then the talk button.
        $this->assertSame('user_phone_number', $withButtons->first()['message']['quick_replies'][0]['content_type']);
        $this->assertSame(Agent::TALK_BUTTON, $withButtons->first()['message']['quick_replies'][1]['title']);

        $this->hook([$this->text('PT', Agent::TALK_BUTTON, 'mid.t2')]);
        $this->fake([]);
        $t = $this->answer('PT');
        // F108: not on the Messenger page — on "যোগাযোগ করতে হবে", with no number yet, tagged and Badda.
        $this->assertStringNotContainsString('কথা বলতে চান', (string) $t->human_reason);
        $call = CallRequest::sole();
        $this->assertNull($call->phone);
        $this->assertSame(CallRequest::TAG_TALK_BADDA, $call->tag);
        $this->assertTrue($call->in_badda);
        $this->assertSame($t->id, $call->messenger_thread_id);
        $this->assertSame($call->id, $t->call_request_id);
        $this->assertStringContainsString('"কথা বলুন" চেপেছেন', $call->reason);
        $this->assertStringContainsString('tableActionRecord='.$t->id, $call->messengerUrl());

        // The number that comes later fills the same entry; the tag stays.
        $this->hook([$this->text('PT', '01822334455', 'mid.t3')]);
        $this->fake(['replies' => ['dhonnobad'], 'phone' => '01822334455', 'customer' => true]);
        $this->answer('PT');
        $this->assertSame(1, CallRequest::count());
        $this->assertSame('01822334455', $call->fresh()->phone);
        $this->assertSame(CallRequest::TAG_TALK_BADDA, $call->fresh()->tag);

        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/admin-tools/call-list')->assertOk()->assertJsonPath('data.0.tag', CallRequest::TAG_TALK_BADDA);
    }

    public function test_a_would_be_customer_goes_on_the_call_list_once_and_is_never_made_a_cook(): void
    {
        $this->hook([$this->text('PC', 'Ami lunch nite chai. Rafi, 01822334455, Middle Badda, road 5, house 12', 'mid.c1')]);
        $this->fake(['name' => 'Rafi', 'phone' => '01822334455', 'area_text' => 'Middle Badda', 'home_address' => 'Middle Badda, road 5, house 12', 'customer' => true]);

        $t = $this->answer('PC');
        $this->assertSame(0, Kitchen::count());
        $call = CallRequest::firstOrFail();
        $this->assertStringContainsString('নতুন গ্রাহক', $call->reason);
        $this->assertStringContainsString('road 5', $call->reason);
        $this->assertSame('customer', CallOnboarding::guessRole($call));

        $this->hook([$this->text('PC', 'thanks', 'mid.c2')]);
        $this->answer('PC');
        $this->assertSame(1, CallRequest::count());
        $this->assertStringContainsString('dawat.cloud/join/area-manager', BotFact::promptText());
    }

    /** F194: with the bot off, Customer Experience hears of a new message (once per burst), and the panel shows who answered. */
    public function test_with_the_bot_off_customer_experience_is_told_and_answers_by_name(): void
    {
        Queue::fake();
        $this->fake([]);
        Graph::setBot(false);
        $cx = User::factory()->create(['name' => 'সুমি', 'email' => 'cx@dawat.test']);
        $cx->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());

        $this->hook([$this->text('P9', 'apnader lunch koto?', 'mid.x1')]);
        $this->hook([$this->text('P9', 'GP house e dite parben?', 'mid.x2')]);

        $told = AppNotification::where('user_id', $cx->id)->get();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('Messenger-এ নতুন মেসেজ', $told->first()->title);
        $this->assertSame([], $this->sent()); // nobody answered automatically

        $t = MessengerThread::where('psid', 'P9')->firstOrFail();
        $this->actingAs($cx->fresh(), 'web');
        $this->travel(2)->minutes(); // a chat counts as waiting after a minute
        $this->assertSame('1', MessengerThreadResource::getNavigationBadge());
        Livewire::test(ManageMessengerThreads::class)
            ->callTableAction('chat', $t, ['reply' => 'ji apu, 130 taka theke'])->assertHasNoTableActionErrors();
        $this->assertSame($cx->id, $t->messages()->where('by', 'admin')->sole()->sent_by);
    }

    public function test_with_the_bot_on_nobody_is_pushed_for_ordinary_messages(): void
    {
        Queue::fake();
        $this->fake([]);
        $this->hook([$this->text('P10', 'hello', 'mid.y1')]);
        $this->assertSame(0, AppNotification::where('title', 'like', 'Messenger-এ নতুন মেসেজ%')->count());
    }
}
