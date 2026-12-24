<?php

namespace Tests\Feature\Staff;

use App\Enums\StaffTaskStatus;
use App\Filament\Pages\MyTasksPage;
use App\Filament\Pages\StaffTasksPage;
use App\Models\StaffSession;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Owner (24 Dec): tasks given each morning, moved along by the person, unfinished ones carried to the next day. */
class StaffTasksTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['phone' => '01300000001', 'name' => 'মালিক']);
        $u->assignRole(Role::findOrCreate(Roles::ADMIN, 'web'));

        return $u->fresh();
    }

    private function cx(): User
    {
        $u = User::factory()->create(['phone' => '01500000001', 'name' => 'রিয়া']);
        $u->assignRole(Role::create(['name' => 'গ্রাহক সেবা টিম', 'guard_name' => 'web']));

        return $u->fresh();
    }

    public function test_lines_become_numbered_tasks_after_the_ones_already_there(): void
    {
        $admin = $this->admin();
        $riya = $this->cx();
        $tasks = StaffTasks::assign($riya, '2026-12-24', "১. অভিযোগে ফোন\n\n2) পিন নেওয়া\n- লিডে ফোন", $admin);
        $this->assertSame(['অভিযোগে ফোন', 'পিন নেওয়া', 'লিডে ফোন'], $tasks->pluck('title')->all());
        $this->assertSame([1, 2, 3], $tasks->pluck('position')->all());
        $this->assertSame(4, StaffTasks::assign($riya, '2026-12-24', 'আরেকটা', $admin)->first()->position);
    }

    public function test_unfinished_tasks_come_first_the_next_day_once_and_stay_off_when_dropped(): void
    {
        $admin = $this->admin();
        $riya = $this->cx();
        [$a, $b, $c] = StaffTasks::assign($riya, '2026-12-23', "এক\nদুই\nতিন", $admin)->all();
        StaffTasks::update($a, $riya, StaffTaskStatus::Done);
        StaffTasks::update($b, $riya, StaffTaskStatus::Doing, 40, 'অর্ধেক হয়েছে');
        StaffTasks::assign($riya, '2026-12-24', 'নতুন', $admin);

        $this->assertSame(2, StaffTasks::carryForward('2026-12-24'));
        $this->assertSame(0, StaffTasks::carryForward('2026-12-24'));

        $today = StaffTask::whereDate('day', '2026-12-24')->orderBy('position')->get();
        $this->assertSame(['দুই', 'তিন', 'নতুন'], $today->pluck('title')->all());
        $this->assertSame([1, 2, 3], $today->pluck('position')->all());
        $this->assertTrue($today[0]->isCarried());
        $this->assertSame(StaffTaskStatus::Doing, $today[0]->status);
        $this->assertSame(40, $today[0]->progress);
        $this->assertSame(1, $today[0]->daysLate());
        $this->assertFalse($today[2]->isCarried());

        // the admin takes "তিন" off today: it does not come back, today or tomorrow
        $today[1]->delete();
        $this->assertSame(0, StaffTasks::carryForward('2026-12-24'));
        $this->assertSame(2, StaffTasks::carryForward('2026-12-25')); // দুই and নতুন
        $this->assertSame(['দুই'], StaffTask::whereDate('day', '2026-12-25')->where('title', '!=', 'নতুন')->pluck('title')->all());
        $this->assertSame(2, StaffTask::whereDate('day', '2026-12-25')->where('title', 'দুই')->first()->daysLate());
    }

    public function test_online_time_and_forgotten_offline_closes_at_night(): void
    {
        $riya = $this->cx();
        Carbon::setTestNow(Carbon::parse('2026-12-24 09:00', 'Asia/Dhaka'));
        StaffTasks::goOnline($riya);
        StaffTasks::goOnline($riya); // twice is once
        Carbon::setTestNow(Carbon::parse('2026-12-24 11:30', 'Asia/Dhaka'));
        StaffTasks::goOffline($riya);
        Carbon::setTestNow(Carbon::parse('2026-12-24 14:00', 'Asia/Dhaka'));
        StaffTasks::goOnline($riya);
        Carbon::setTestNow(Carbon::parse('2026-12-24 15:00', 'Asia/Dhaka'));
        $this->assertSame(210, StaffTasks::minutesOn($riya->id, '2026-12-24'));
        $this->assertSame(2, StaffSession::count());

        Carbon::setTestNow(Carbon::parse('2026-12-25 08:00', 'Asia/Dhaka'));
        StaffTasks::carryForward();
        $this->assertNull(StaffTasks::openSession($riya));
        $this->assertSame(150 + 599, StaffTasks::minutesOn($riya->id, '2026-12-24'));
        Carbon::setTestNow();
    }

    public function test_every_staff_member_has_their_list_only_admins_the_board(): void
    {
        $riya = $this->cx();
        $this->assertTrue(AdminFeatures::allows(MyTasksPage::class, $riya));
        $this->assertFalse(AdminFeatures::allows(StaffTasksPage::class, $riya));
        $this->assertTrue(AdminFeatures::allows(StaffTasksPage::class, $this->admin()));
    }

    public function test_the_person_moves_a_task_along_from_her_page(): void
    {
        $admin = $this->admin();
        $riya = $this->cx();
        $task = StaffTasks::assign($riya, StaffTasks::today(), 'অভিযোগে ফোন', $admin)->first();

        $this->actingAs($riya);
        Livewire::test(MyTasksPage::class)->assertOk()->assertSee('অভিযোগে ফোন')
            ->callAction('online')
            ->callTableAction('start', $task)
            ->callTableAction('update', $task, ['status' => 'doing', 'progress' => '60', 'note' => '৩ জনকে করা হয়েছে']);
        $task->refresh();
        $this->assertSame(StaffTaskStatus::Doing, $task->status);
        $this->assertSame(60, $task->progress);
        $this->assertSame('৩ জনকে করা হয়েছে', $task->note);
        $this->assertSame(2, $task->updates()->count());
        $this->assertNotNull(StaffTasks::openSession($riya));

        $this->actingAs($admin);
        Livewire::test(StaffTasksPage::class)->assertOk()->assertSee('রিয়া')->assertSee('৩ জনকে করা হয়েছে')
            ->callAction('assign', ['user_id' => $riya->id, 'day' => StaffTasks::today(), 'lines' => "পিন নেওয়া\nলিডে ফোন"])
            ->assertHasNoActionErrors();
        $this->assertSame(3, StaffTask::where('user_id', $riya->id)->count());
    }
}
