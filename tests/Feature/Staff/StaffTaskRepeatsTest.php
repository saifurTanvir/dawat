<?php

namespace Tests\Feature\Staff;

use App\Filament\Pages\StaffTasksPage;
use App\Filament\Resources\StaffTaskRepeats\Pages\ManageStaffTaskRepeats;
use App\Models\StaffTask;
use App\Models\StaffTaskRepeat;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F248 (owner, 28 Dec): repeating tasks, copies, descriptions, ongoing or due. */
class StaffTaskRepeatsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $phone, string $name, string $role = 'গ্রাহক সেবা টিম'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->assignRole(Role::findOrCreate($role, 'web'));

        return $u->fresh();
    }

    public function test_a_task_every_two_hours_on_work_days(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $this->travelTo(Carbon::parse('2026-12-27 04:05', 'UTC')); // Sunday 10:05 Dhaka

        $this->actingAs($admin);
        Livewire::test(ManageStaffTaskRepeats::class)->callAction('create', [
            'user_id' => $riya->id, 'title' => 'Messenger দেখা', 'estimate' => '15m', 'days' => 'weekdays', 'weekdays' => ['0', '1', '2', '3', '4'],
            'starts_on' => '2026-12-27', 'times' => 'hourly', 'from' => '10:00', 'until' => '16:00', 'every_hours' => 2, 'active' => true,
        ])->assertHasNoActionErrors();
        $r = StaffTaskRepeat::firstOrFail();
        $this->assertCount(4, $r->slots('2026-12-27')); // 10, 12, 2, 4
        $this->assertSame([], $r->slots('2026-12-25')); // a Friday

        // made right away for 10:00; again later at 12:00, never twice
        $this->assertSame(1, StaffTask::where('repeat_id', $r->id)->count());
        $first = StaffTask::where('repeat_id', $r->id)->first();
        $this->assertSame([15, '2026-12-27'], [$first->estimate_minutes, $first->due_on->toDateString()]);
        $this->assertStringContainsString('Messenger দেখা (', $first->title);
        StaffTasks::runRepeats();
        $this->assertSame(1, StaffTask::where('repeat_id', $r->id)->count());
        $this->travelTo(Carbon::parse('2026-12-27 06:01', 'UTC'));
        $this->assertSame(1, StaffTasks::runRepeats());
        $this->assertSame(2, StaffTask::where('repeat_id', $r->id)->count());

        // the missed ones are not carried to the next day
        $this->travelTo(Carbon::parse('2026-12-27 18:10', 'UTC')); // Monday 00:10 Dhaka
        StaffTasks::carryForward();
        $this->assertSame(0, StaffTask::whereNotNull('carried_from_id')->count());

        // every 3 days, once a day
        $r2 = StaffTaskRepeat::create(['user_id' => $riya->id, 'title' => 'বিল তোলা', 'days' => 'every', 'every_days' => 3, 'times' => 'once', 'at' => '11:00', 'starts_on' => '2026-12-27']);
        $this->assertCount(1, $r2->slots('2026-12-30'));
        $this->assertSame([], $r2->slots('2026-12-29'));
        $this->assertStringContainsString('প্রতি ৩ দিন পরপর', $r2->rule());
    }

    public function test_copy_description_ongoing_and_default_deadline(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $sumi = $this->staff('01500000002', 'সুমি');
        $today = StaffTasks::today();

        $this->actingAs($admin);
        // the description goes on every task; the deadline starts as the day
        Livewire::test(StaffTasksPage::class)->callAction('assign', ['user_id' => $riya->id, 'day' => $today, 'lines' => "এক\nদুই", 'details' => 'খুব জরুরি', 'deadline' => 'due'])
            ->assertHasNoActionErrors();
        $this->assertSame(['খুব জরুরি', 'খুব জরুরি'], StaffTask::orderBy('position')->pluck('details')->all());
        $this->assertSame($today, StaffTask::first()->due_on->toDateString());

        // ongoing: no deadline
        Livewire::test(StaffTasksPage::class)->callAction('assign', ['user_id' => $riya->id, 'day' => $today, 'lines' => 'গৃহিণী খোঁজা', 'deadline' => 'ongoing'])
            ->assertHasNoActionErrors();
        $ongoing = StaffTask::where('title', 'গৃহিণী খোঁজা')->firstOrFail();
        $this->assertTrue($ongoing->ongoing);
        $this->assertNull($ongoing->due_on);

        // a copy for two people, fresh
        $ongoing->forceFill(['status' => 'doing', 'spent_minutes' => 30, 'estimate_minutes' => 60])->save();
        Livewire::test(StaffTasksPage::class)->callTableAction('copy', $ongoing, ['user_ids' => [$riya->id, $sumi->id], 'day' => $today])->assertHasNoTableActionErrors();
        $copies = StaffTask::where('title', 'গৃহিণী খোঁজা')->whereKeyNot($ongoing->id)->get();
        $this->assertCount(2, $copies);
        $this->assertTrue($copies->every(fn ($c) => $c->status->value === 'todo' && $c->ongoing && $c->estimate_minutes === 60 && $c->spent_minutes === null));
    }
}
