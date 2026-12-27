<?php

namespace Tests\Feature\Staff;

use App\Enums\StaffTaskStatus;
use App\Filament\Pages\DecisionsPage;
use App\Filament\Pages\SchedulePage;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Models\Meeting;
use App\Models\Plan;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F247 (owner, 28 Dec): plans and steps, the week's schedule, the decisions log. */
class PlansTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $phone, string $name, string $role = 'গ্রাহক সেবা টিম'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->assignRole(Role::findOrCreate($role, 'web'));

        return $u->fresh();
    }

    public function test_a_plan_its_steps_and_who_sees_it(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $other = $this->staff('01500000002', 'অন্যজন');
        $today = StaffTasks::today();

        $this->actingAs($admin);
        Livewire::test(CreatePlan::class)->fillForm([
            'title' => 'বাড্ডায় ৩০ জন গ্রাহক', 'goal' => '৩০ জন নিয়মিত', 'starts_on' => $today, 'ends_on' => now()->addDays(20)->toDateString(), 'status' => 'active',
            'steps' => [
                ['title' => '৫০টা লিডে ফোন', 'user_id' => $riya->id, 'due_on' => $today, 'estimate' => '২ঘ', 'done' => false],
                ['title' => 'লিফলেট', 'user_id' => null, 'due_on' => '2026-01-01', 'estimate' => null, 'done' => true],
            ],
        ])->call('create')->assertHasNoFormErrors();
        $plan = Plan::firstOrFail();
        $this->assertSame(['done' => 1, 'total' => 2, 'percent' => 50], $plan->fresh()->progress());
        $this->assertSame(120, $plan->steps()->first()->estimate_minutes);

        // the step goes to Riya's tasks; when that task is done (even a day later), the step is done
        Livewire::test(EditPlan::class, ['record' => $plan->id])->callAction('sendSteps');
        $task = StaffTask::where('user_id', $riya->id)->firstOrFail();
        $this->assertSame([120, $today], [$task->estimate_minutes, $task->due_on->toDateString()]);
        $this->travel(1)->days();
        StaffTasks::carryForward();
        StaffTasks::update(StaffTask::where('carried_from_id', $task->id)->firstOrFail(), $riya, StaffTaskStatus::Done);
        $this->assertSame(100, $plan->fresh()->progress()['percent']);

        // Riya (a step's person) sees it but cannot change it; someone else does not see it
        $this->actingAs($riya);
        $this->get('/admin/plans/'.$plan->id)->assertOk();
        $this->get('/admin/plans/'.$plan->id.'/edit')->assertForbidden();
        $this->actingAs($other);
        $this->get('/admin/plans/'.$plan->id)->assertNotFound();
        Livewire::test(ListPlans::class)->assertCanNotSeeTableRecords([$plan]);
    }

    public function test_the_week_and_the_decisions(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $other = $this->staff('01500000002', 'অন্যজন');
        $m = Meeting::create(['title' => 'দাম নিয়ে কথা', 'starts_at' => now()->addHour(), 'created_by' => $admin->id, 'decisions' => ['প্লেট ১২০ টাকা', 'বাড্ডায় আগে']]);
        $m->attendees()->sync([$admin->id, $riya->id]);
        StaffTasks::assign($riya, StaffTasks::today(), 'অফিসে ফোন', $admin, null, 30, StaffTasks::today());

        $this->actingAs($riya);
        Livewire::test(SchedulePage::class)->assertOk()->assertSee('দাম নিয়ে কথা')->assertSee('অফিসে ফোন');
        Livewire::test(DecisionsPage::class)->assertSee('প্লেট ১২০ টাকা')->set('q', 'বাড্ডা')->assertSee('বাড্ডায় আগে')->assertDontSee('প্লেট ১২০ টাকা');

        $this->actingAs($other);
        Livewire::test(SchedulePage::class)->assertOk()->assertDontSee('দাম নিয়ে কথা')->assertDontSee('অফিসে ফোন');
        Livewire::test(DecisionsPage::class)->assertDontSee('প্লেট ১২০ টাকা');

        $this->actingAs($admin);
        Livewire::test(SchedulePage::class)->assertSee('অফিসে ফোন')->assertSee('রিয়া');
    }
}
