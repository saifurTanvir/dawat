<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\StaffActivityPage;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\ActivityLog;
use App\Models\FormLead;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_logins_failures_and_staff_changes_are_logged_without_secrets(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'মালিক']);
        event(new Login('web', $admin, false));
        event(new Failed('web', null, ['phone' => '01300000009', 'password' => 'x']));

        $this->actingAs($admin);
        $this->app['env'] = 'testing';
        // Model changes are only logged for web requests, not console — simulate via the helper.
        $lead = FormLead::create(['meta_lead_id' => 'L1', 'name' => 'Fahad', 'status' => 'new']);
        Activity::model('updated', tap($lead)->update(['status' => 'called']) ? $lead : $lead);

        $this->assertDatabaseHas('activity_logs', ['event' => 'login', 'user_id' => $admin->id]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'login_failed', 'who' => '01300000009']);
        $this->assertSame(['new', 'called'], ActivityLog::where('event', 'updated')->where('subject_type', 'FormLead')->value('changes')['status']);
        $this->assertStringNotContainsString('"x"', (string) ActivityLog::where('event', 'login_failed')->value('changes'));
    }

    public function test_change_values_and_secret_masking(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $u = User::factory()->create(['name' => 'পুরনো']);
        $u->name = 'নতুন';
        $u->password = 'secret123';
        $u->save();
        Activity::model('updated', $u);

        $row = ActivityLog::where('event', 'updated')->oldest('id')->firstOrFail();
        $this->assertSame(['পুরনো', 'নতুন'], $row->changes['name']);
        $this->assertSame('••••', $row->changes['password'][1]);
    }

    public function test_pages_open_for_admin_only(): void
    {
        $admin = User::factory()->admin()->create();
        ActivityLog::create(['user_id' => $admin->id, 'who' => 'a', 'event' => 'login']);
        $this->actingAs($admin);
        Livewire::test(ListActivityLogs::class)->assertOk();
        Livewire::test(StaffActivityPage::class)->assertOk()->assertSee($admin->name ?: $admin->phone);

        $cx = User::factory()->create();
        $cx->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());
        $this->actingAs($cx);
        $this->assertFalse(StaffActivityPage::canAccess());
    }

    public function test_archive_moves_old_lines_into_a_blob(): void
    {
        ActivityLog::create(['who' => 'x', 'event' => 'login', 'created_at' => now()->subDays(200)]);
        ActivityLog::create(['who' => 'y', 'event' => 'login']);

        $this->artisan('activity:archive')->assertSuccessful();

        $this->assertSame(1, ActivityLog::count());
        $blob = \DB::table('activity_log_archives')->first();
        $this->assertSame(1, $blob->rows);
        $this->assertStringContainsString('"who":"x"', gzdecode($blob->data));
    }
}
