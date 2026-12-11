<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\BotFactChanges\Pages\ManageBotFactChanges;
use App\Filament\Resources\BotFacts\Pages\ManageBotFacts;
use App\Models\AppNotification;
use App\Models\BotFact;
use App\Models\BotFactChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F183 (owner, 11 Dec): staff changes to the bot's knowledge wait for an admin. */
class BotFactApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->staff = User::factory()->create(['name' => 'সুমি', 'email' => 'cx@dawat.test']);
        $this->staff->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());
        $this->staff = $this->staff->fresh();
    }

    private function fact(): BotFact
    {
        return BotFact::create(['topic' => 'টাকা কখন', 'body' => 'প্রতিদিন সন্ধ্যায়।', 'audience' => 'cook', 'is_active' => true, 'sort_order' => 10]);
    }

    public function test_a_staff_edit_waits_and_the_admin_is_told(): void
    {
        $fact = $this->fact();
        $this->actingAs($this->staff, 'web');

        Livewire::test(ManageBotFacts::class)
            ->callTableAction('edit', $fact, ['topic' => 'টাকা কখন', 'body' => 'প্রতি শুক্রবার।', 'audience' => 'cook', 'is_active' => true, 'sort_order' => 10])
            ->assertHasNoTableActionErrors();

        $this->assertSame('প্রতিদিন সন্ধ্যায়।', $fact->fresh()->body); // the bot still reads the old text
        $change = BotFactChange::sole();
        $this->assertSame('pending', $change->status);
        $this->assertSame('update', $change->action);
        $this->assertSame('প্রতি শুক্রবার।', $change->data['body']);
        $this->assertSame('প্রতিদিন সন্ধ্যায়।', $change->before['body']);
        $this->assertTrue(AppNotification::where('user_id', $this->admin->id)->where('title', 'বটের জ্ঞানে বদলের অনুরোধ')->exists());
        $this->assertStringNotContainsString('প্রতি শুক্রবার', BotFact::promptText());
    }

    public function test_the_admin_approves_and_the_bot_reads_the_new_text(): void
    {
        $fact = $this->fact();
        $this->actingAs($this->staff, 'web');
        Livewire::test(ManageBotFacts::class)
            ->callTableAction('edit', $fact, ['topic' => 'টাকা কখন', 'body' => 'প্রতি শুক্রবার।', 'audience' => 'cook', 'is_active' => true, 'sort_order' => 10]);
        $change = BotFactChange::sole();

        // Staff see their request but cannot approve it.
        Livewire::test(ManageBotFactChanges::class)->assertCanSeeTableRecords([$change])->assertTableActionHidden('approve', $change);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web');
        Livewire::test(ManageBotFactChanges::class)->callTableAction('approve', $change);

        $this->assertSame('প্রতি শুক্রবার।', $fact->fresh()->body);
        $this->assertSame('approved', $change->fresh()->status);
        $this->assertStringContainsString('প্রতি শুক্রবার', BotFact::promptText());
        $this->assertTrue(AppNotification::where('user_id', $this->staff->id)->where('title', 'বটের জ্ঞানে আপনার বদল চালু হয়েছে')->exists());
    }

    public function test_a_new_fact_from_staff_appears_only_after_approval_and_can_be_rejected(): void
    {
        $before = BotFact::count();
        $this->actingAs($this->staff, 'web');
        Livewire::test(ManageBotFacts::class)
            ->callAction('create', ['topic' => 'ছুটির দিন', 'body' => 'শুক্রবার বন্ধ।', 'audience' => 'all', 'is_active' => true, 'sort_order' => 20])
            ->assertHasNoActionErrors();
        $this->assertSame($before, BotFact::count());

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web');
        Livewire::test(ManageBotFactChanges::class)->callTableAction('reject', BotFactChange::sole(), ['note' => 'শুক্রবারও চলে']);

        $this->assertSame($before, BotFact::count());
        $this->assertFalse(BotFact::where('topic', 'ছুটির দিন')->exists());
        $this->assertSame('rejected', BotFactChange::sole()->status);
        $this->assertTrue(AppNotification::where('user_id', $this->staff->id)->where('title', 'বটের জ্ঞানে আপনার বদল নেওয়া হয়নি')->exists());
    }

    public function test_admin_edits_go_through_at_once(): void
    {
        $fact = $this->fact();
        $this->actingAs($this->admin, 'web');
        Livewire::test(ManageBotFacts::class)
            ->callTableAction('edit', $fact, ['topic' => 'টাকা কখন', 'body' => 'প্রতি শুক্রবার।', 'audience' => 'cook', 'is_active' => true, 'sort_order' => 10]);

        $this->assertSame('প্রতি শুক্রবার।', $fact->fresh()->body);
        $this->assertSame(0, BotFactChange::count());
    }
}
