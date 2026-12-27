<?php

namespace Tests\Feature\Staff;

use App\Enums\MeetingStatus;
use App\Filament\Resources\Meetings\Pages\CreateMeeting;
use App\Filament\Resources\Meetings\Pages\EditMeeting;
use App\Filament\Resources\Meetings\Pages\ListMeetings;
use App\Models\Meeting;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Staff\Meetings;
use App\Services\Staff\StaffTasks;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F246 (owner, 28 Dec): meetings — only their people see them; to-dos become team tasks. */
class MeetingsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $phone, string $name, string $role = 'গ্রাহক সেবা টিম'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->assignRole(Role::findOrCreate($role, 'web'));

        return $u->fresh();
    }

    public function test_a_meeting_its_people_and_its_to_dos(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $riya = $this->staff('01500000001', 'রিয়া');
        $other = $this->staff('01500000002', 'অন্যজন');

        $this->actingAs($admin);
        Livewire::test(CreateMeeting::class)->fillForm([
            'title' => 'বাড্ডার গ্রাহক বাড়ানো', 'starts_at' => now('Asia/Dhaka')->addMinutes(20)->format('Y-m-d H:i:s'), 'kind' => 'team', 'status' => 'planned',
            'attendees' => [$riya->id], 'agenda' => 'লিড', 'decisions' => ['d1' => ['text' => 'প্রতিদিন ১০টা লিডে ফোন']],
            'actions' => [['title' => '১০টা লিডে ফোন', 'user_id' => $riya->id, 'estimate' => '১ঘ', 'due_on' => '2026-12-31']],
        ])->call('create')->assertHasNoFormErrors();

        $m = Meeting::firstOrFail();
        $this->assertSame([$admin->id, $riya->id], $m->attendees()->pluck('users.id')->sort()->values()->all());
        $this->assertSame(['প্রতিদিন ১০টা লিডে ফোন'], $m->decisions);
        $this->assertSame(60, $m->actions()->first()->estimate_minutes);

        // to-dos go to Riya's list, once
        Livewire::test(EditMeeting::class, ['record' => $m->id])->callAction('sendActions');
        $task = StaffTask::where('user_id', $riya->id)->firstOrFail();
        $this->assertSame('১০টা লিডে ফোন', $task->title);
        $this->assertSame([60, '2026-12-31'], [$task->estimate_minutes, $task->due_on->toDateString()]);
        $this->assertSame(0, Meetings::sendActions($m, $admin));

        // reminder half an hour before, once
        $this->assertSame(2, Meetings::remind());
        $this->assertSame(0, Meetings::remind());

        // Riya sees it and cannot change it; someone not in it does not see it
        $this->actingAs($riya);
        $this->get('/admin/meetings/'.$m->id)->assertOk()->assertSee('বাড্ডার গ্রাহক বাড়ানো');
        $this->get('/admin/meetings/'.$m->id.'/edit')->assertForbidden();
        $this->actingAs($other);
        $this->get('/admin/meetings/'.$m->id)->assertNotFound();
        Livewire::test(ListMeetings::class)->assertCanNotSeeTableRecords([$m]);

        // minutes go out; the meeting is marked done
        $this->actingAs($admin);
        $m->update(['minutes' => 'সবাই রাজি']);
        Livewire::test(EditMeeting::class, ['record' => $m->id])->callAction('sendMinutes');
        $this->assertSame(MeetingStatus::Done, $m->fresh()->status);
        $this->assertNotNull($m->fresh()->minutes_sent_at);
        $this->assertSame(StaffTasks::today(), $task->day->toDateString());
    }
}
