<?php

namespace Tests\Feature\Staff;

use App\Enums\StaffTaskStatus;
use App\Filament\Pages\MyTasksPage;
use App\Filament\Pages\TicketPage;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F251 (owner, 29 Dec): a task is a ticket — a number, a link, comments (also when closed). */
class TicketsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $phone, string $name, string $role = 'গ্রাহক সেবা টিম'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->assignRole(Role::findOrCreate($role, 'web'));

        return $u->fresh();
    }

    public function test_ticket_number_link_and_comments(): void
    {
        $admin = $this->staff('01300000001', 'মালিক', Roles::ADMIN);
        $toma = $this->staff('01500000001', 'Toma');
        $other = $this->staff('01500000002', 'অন্যজন');
        $task = StaffTasks::assign($toma, StaffTasks::today(), 'BUET-এর অর্ডার কনফার্ম', $admin)->first();

        // carried to the next day, still one ticket
        $this->travel(1)->days();
        StaffTasks::carryForward();
        $next = StaffTask::where('carried_from_id', $task->id)->firstOrFail();
        $this->assertSame('T-'.$task->id, $next->key());
        StaffTasks::update($next, $toma, StaffTaskStatus::Done);

        // the owner comments on the closed ticket; Toma hears of it, and answers
        $this->actingAs($admin);
        Livewire::test(TicketPage::class, ['id' => 'T-'.$next->id])->assertOk()->assertSee('BUET-এর অর্ডার কনফার্ম')
            ->set('body', 'রিপ্লাই না এলে কাল আবার ফোন দিও')->call('addComment')->assertHasNoErrors()
            ->assertSee('রিপ্লাই না এলে কাল আবার ফোন দিও');
        $this->assertSame(1, $task->comments()->count());

        $this->actingAs($toma);
        Livewire::test(TicketPage::class, ['id' => (string) $task->id])->assertSee('রিপ্লাই না এলে')->set('body', 'ঠিক আছে')->call('addComment');
        $this->assertSame(2, $task->comments()->count());
        Livewire::test(MyTasksPage::class)->call('pickTab', 'all')->assertSee('T-'.$task->id)->assertSee('২টা কমেন্ট');

        // someone else cannot see it; an empty comment is refused
        $this->actingAs($other);
        Livewire::test(TicketPage::class, ['id' => (string) $task->id])->assertDontSee('BUET-এর অর্ডার কনফার্ম')->assertSee('দেখার অনুমতি নেই');
        $this->actingAs($admin);
        Livewire::test(TicketPage::class, ['id' => (string) $task->id])->set('body', ' ')->call('addComment')->assertHasErrors('body');
        $this->assertStringContainsString('/admin/ticket?id='.$task->id, Livewire::test(TicketPage::class, ['id' => (string) $task->id])->instance()->copyText());
    }
}
