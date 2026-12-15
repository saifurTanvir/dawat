<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\OpsStatus;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Models\Kitchen;
use App\Models\MessengerThread;
use App\Models\OpsHeartbeat;
use App\Models\User;
use App\Services\Messenger\Graph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F78: reply loops check in; the status page shows running / stopped. */
class OpsStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_check_in_and_page_shows_running(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->postJson('/admin-tools/heartbeat', ['channel' => 'messenger', 'sent' => 7, 'pending' => 12, 'note' => 'বুধবারের থ্রেড চলছে'])
            ->assertCreated();

        $this->get('/admin/status')
            ->assertOk()
            ->assertSee('চলছে')
            ->assertSee('বুধবারের থ্রেড চলছে')
            ->assertSee('শুরু হয়নি'); // WhatsApp has not checked in
    }

    public function test_silent_loop_shows_as_stopped(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $beat = OpsHeartbeat::create(['channel' => 'messenger', 'sent' => 1]);
        $beat->forceFill(['created_at' => now()->subMinutes(OpsHeartbeat::STALE_MINUTES + 5)])->save();

        $this->get('/admin/status')->assertOk()->assertSee('থেমে আছে');
    }

    public function test_only_admins_can_check_in_or_see_the_page(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/admin-tools/heartbeat', ['channel' => 'messenger'])->assertForbidden();
        $this->get('/admin/status')->assertForbidden();
    }

    public function test_unknown_channel_is_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->postJson('/admin-tools/heartbeat', ['channel' => 'sms'])->assertUnprocessable();
    }

    public function test_dashboard_shows_the_summary_to_admins(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        OpsHeartbeat::create(['channel' => 'messenger', 'sent' => 5, 'pending' => 3]);

        $this->get('/admin')->assertOk()->assertSee('বিস্তারিত দেখুন')->assertSee('চলছে');
    }

    public function test_whatsapp_check_shows_when_it_was_checked_what_came_and_what_was_done(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->postJson('/admin-tools/heartbeat', [
            'channel' => 'whatsapp', 'found' => 2, 'sent' => 1, 'note' => 'দুপুরের চেক',
            'details' => [
                ['who' => '01616468999', 'said' => 'আসসালামু আলাইকুম', 'did' => 'যোগ দেওয়ার নিয়ম জানানো হলো'],
                ['who' => '01791249228', 'said' => 'ফোন দেবেন', 'did' => 'কল তালিকায় যোগ'],
            ],
        ])->assertCreated();
        $this->postJson('/admin-tools/heartbeat', ['channel' => 'whatsapp', 'found' => 0])->assertCreated();

        $this->get('/admin/status')->assertOk()
            ->assertSee('WhatsApp চেকের হিসাব')
            ->assertSee('কিছু আসেনি')
            ->assertSee('কল তালিকায় যোগ')
            ->assertSee('01616468999');

        // Checked by hand hourly: 40 minutes of silence is still "running", 80 is stopped.
        OpsHeartbeat::query()->update(['created_at' => now()->subMinutes(40)]);
        $this->assertSame('ok', OpsHeartbeat::summary()['whatsapp']['state']);
        OpsHeartbeat::query()->update(['created_at' => now()->subMinutes(80)]);
        $this->assertSame('stopped', OpsHeartbeat::summary()['whatsapp']['state']);
    }

    public function test_pin_stats_splits_pinless_cooks_by_messenger_reach(): void
    {
        $open = Kitchen::factory()->approved()->create(['location' => null]);
        $old = Kitchen::factory()->approved()->create(['location' => null]);
        Kitchen::factory()->approved()->create(['location' => null]);
        MessengerThread::create(['psid' => 'P1', 'kitchen_id' => $open->id, 'last_in_at' => now()->subDay()]);
        MessengerThread::create(['psid' => 'P2', 'facts' => ['phone' => $old->user->phone], 'last_in_at' => now()->subDays(9)]);

        $this->artisan('ops:pin-stats')
            ->expectsOutputToContain('no pin, reachable on Messenger now: 1 (reminded in last 12h: 0)')
            ->expectsOutputToContain('no pin, Messenger chat older than 7 days: 1')
            ->expectsOutputToContain('no pin, no Messenger chat: 1')
            ->assertSuccessful();
    }

    public function test_pinless_cooks_outside_messenger_come_with_their_pin_link_for_admins_only(): void
    {
        $inside = Kitchen::factory()->approved()->create(['location' => null]);
        $outside = Kitchen::factory()->approved()->create(['location' => null]);
        MessengerThread::create(['psid' => 'P1', 'kitchen_id' => $inside->id, 'last_in_at' => now()->subDay()]);

        $this->actingAs(User::factory()->create());
        $this->getJson('/admin-tools/pinless-outside-messenger')->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/admin-tools/pinless-outside-messenger')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $outside->id)
            ->assertJsonPath('data.0.reach', 'none')
            ->assertJsonPath('data.0.phone', $outside->user->phone);
    }

    /** F124: each kitchen count opens the kitchen list with the same rows. */
    public function test_kitchen_counts_open_the_matching_kitchen_list(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $old = Kitchen::factory()->approved()->create(['created_at' => now()->subDays(3), 'daily_plates' => 4]);
        $pinless = Kitchen::factory()->approved()->create(['created_at' => now()->subDays(2), 'location' => null]);
        $newPending = Kitchen::factory()->create();
        $newApprovedPinless = Kitchen::factory()->approved()->create(['location' => null, 'daily_plates' => 2]);

        $page = $this->get('/admin/status')->assertOk();

        $cases = [
            'today' => [['joined_today' => ['isActive' => true]], [$newPending, $newApprovedPinless], [$old, $pinless]],
            'total' => [['status' => ['value' => 'approved']], [$old, $pinless, $newApprovedPinless], [$newPending]],
            'pinless' => [['status' => ['value' => 'approved'], 'no_pin' => ['isActive' => true]], [$pinless, $newApprovedPinless], [$old, $newPending]],
            'plates' => [['status' => ['value' => 'approved'], 'plates_known' => ['isActive' => true]], [$old, $newApprovedPinless], [$pinless, $newPending]],
        ];

        foreach ($cases as [$filters, $shown, $hidden]) {
            $page->assertSee(e(OpsStatus::kitchensUrl($filters)), false);

            Livewire::withQueryParams(['filters' => $filters])
                ->test(ListKitchens::class)
                ->assertCanSeeTableRecords($shown)
                ->assertCanNotSeeTableRecords($hidden)
                ->assertCountTableRecords(count($shown));
        }
    }

    /** F126: the numbers beside the menu say what they count when hovered. */
    public function test_menu_numbers_explain_themselves_on_hover(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Kitchen::factory()->count(3)->create();
        Graph::setBot(true); // F194: with the bot off the badge counts every unanswered chat
        MessengerThread::create(['psid' => 'P9', 'needs_human' => true, 'last_in_at' => now()]);

        $this->get('/admin')->assertOk()
            ->assertSee('৩ জন গৃহিণী অনুমোদনের অপেক্ষায়', false)
            ->assertSee('১টা চ্যাটে বট উত্তর দিতে পারেনি', false);
    }
}
