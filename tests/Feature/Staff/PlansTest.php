<?php

namespace Tests\Feature\Staff;

use App\Enums\StaffTaskStatus;
use App\Filament\Pages\DecisionsPage;
use App\Filament\Pages\SchedulePage;
use App\Filament\Resources\Meetings\Pages\ViewMeeting;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Plans\Pages\ViewPlan;
use App\Models\Meeting;
use App\Models\Plan;
use App\Models\StaffTask;
use App\Models\StaffTaskRepeat;
use App\Models\User;
use App\Services\Staff\Plans;
use App\Services\Staff\StaffTasks;
use App\Support\Roles;
use App\Support\ShareText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    /** Owner (28 Dec): a plan or a meeting as text to paste into WhatsApp. */
    public function test_share_as_text(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $plan = Plan::create(['title' => 'বাড্ডায় ৩০ জন', 'goal' => '৩০ জন নিয়মিত', 'status' => 'active', 'lead_id' => $riya->id, 'created_by' => $admin->id]);
        $plan->steps()->create(['position' => 1, 'title' => 'লিডে ফোন', 'user_id' => $riya->id, 'due_on' => '2026-12-30', 'estimate_minutes' => 90]);
        $plan->steps()->create(['position' => 2, 'title' => 'লিফলেট', 'done_at' => now()]);
        $text = ShareText::plan($plan->fresh());
        $this->assertStringContainsString('*বাড্ডায় ৩০ জন*', $text);
        $this->assertStringContainsString('⬜ লিডে ফোন — রিয়া · ৩০ ডিসে-এর মধ্যে · ১ঘ ৩০মি', $text);
        $this->assertStringContainsString('✅ লিফলেট', $text);
        $this->assertStringContainsString('১/২ ধাপ', $text);

        $m = Meeting::create(['title' => 'দাম', 'starts_at' => now(), 'created_by' => $admin->id, 'decisions' => ['প্লেট ১২০ টাকা'], 'minutes' => 'কথা হলো']);
        $m->attendees()->sync([$admin->id, $riya->id]);
        $m->actions()->create(['title' => 'লিফলেট প্রিন্ট', 'user_id' => $riya->id, 'due_on' => '2026-12-30']);
        $mt = ShareText::meeting($m->fresh());
        foreach (['*দাম*', 'মালিক, রিয়া', '*মিনিটস*', '১. প্লেট ১২০ টাকা', '১. লিফলেট প্রিন্ট — রিয়া · ৩০ ডিসে-এর মধ্যে'] as $want) {
            $this->assertStringContainsString($want, $mt);
        }

        $this->actingAs($admin);
        Livewire::test(ViewPlan::class, ['record' => $plan->id])->assertActionVisible('shareText')->mountAction('shareText')->assertHasNoErrors();
        Livewire::test(ViewMeeting::class, ['record' => $m->id])->assertActionVisible('shareText')->mountAction('shareText')->assertHasNoErrors();
    }

    /** F250: a step every day (or every few hours) while the plan runs, until its date. */
    public function test_a_step_that_comes_every_day(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $this->travelTo(Carbon::parse('2026-12-28 05:00', 'UTC')); // Monday 11:00 Dhaka

        $this->actingAs($admin);
        Livewire::test(CreatePlan::class)->fillForm([
            'title' => 'কম্বো প্যাক', 'starts_on' => '2026-12-28', 'ends_on' => '2026-12-31', 'status' => 'active',
            'steps' => [
                ['title' => 'বাদাম-খেজুর প্যাক', 'user_id' => $riya->id, 'due_on' => '2026-12-30', 'estimate' => '1h', 'done' => false, 'repeat_days' => 'daily', 'times' => 'once', 'at' => '10:00'],
                ['title' => 'Messenger দেখা', 'user_id' => $riya->id, 'due_on' => null, 'estimate' => null, 'done' => false, 'repeat_days' => 'daily', 'times' => 'hourly', 'from' => '10:00', 'until' => '14:00', 'every_hours' => 2],
            ],
        ])->call('create')->assertHasNoFormErrors();
        $plan = Plan::firstOrFail();
        [$pack, $msgr] = $plan->steps()->get()->all();

        // today's 10:00 pack and the 10:00 Messenger came right away; 12:00 later
        $this->assertSame(1, StaffTask::where('title', 'বাদাম-খেজুর প্যাক')->count());
        $this->assertSame(60, StaffTask::where('title', 'বাদাম-খেজুর প্যাক')->first()->estimate_minutes);
        $this->assertSame(1, StaffTask::where('title', 'like', 'Messenger দেখা (%')->count());
        $this->travelTo(Carbon::parse('2026-12-28 06:01', 'UTC'));
        StaffTasks::runRepeats();
        $this->assertSame(2, StaffTask::where('title', 'like', 'Messenger দেখা (%')->count());

        // the next days until the step's date, then no more; not sent by hand
        foreach (['2026-12-29', '2026-12-30', '2026-12-31'] as $day) {
            $this->travelTo(Carbon::parse($day.' 05:00', 'UTC'));
            StaffTasks::runRepeats();
        }
        $this->assertSame(3, StaffTask::where('title', 'বাদাম-খেজুর প্যাক')->count()); // 28, 29, 30 — not 31
        $this->assertStringContainsString('৩ দিনের ০ দিন হয়েছে', $pack->fresh()->repeatLine());
        $this->assertFalse(Plans::sendSteps($plan, $admin) > 0);

        // the plan done → nothing more comes
        $plan->update(['status' => 'done']);
        $this->assertFalse(StaffTaskRepeat::where('plan_step_id', $msgr->id)->first()->active);
        $this->assertStringContainsString('🔁', ShareText::plan($plan->fresh()));
    }
}
