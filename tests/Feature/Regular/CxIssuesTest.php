<?php

namespace Tests\Feature\Regular;

use App\Enums\MealSlot;
use App\Filament\Resources\CxIssues\Pages\ManageCxIssues;
use App\Models\AppNotification;
use App\Models\Area;
use App\Models\Customer;
use App\Models\CxIssue;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Kitchens\CookActions;
use App\Services\Kitchens\CookDay;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\PairsLikeBeforeF55;
use Tests\TestCase;

/** F188 (owner, 12 Dec): customer and cook problems go to Customer Experience, not the area manager. */
class CxIssuesTest extends TestCase
{
    use PairsLikeBeforeF55;
    use RefreshDatabase;

    private Kitchen $kitchen;

    private User $shahidar;

    private User $admin;

    private User $cx;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-24 16:00', 'Asia/Dhaka'));
        $area = Area::factory()->create();
        $this->kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'display_name' => 'রহিমার রান্নাঘর']);
        $this->admin = User::factory()->admin()->create();
        $this->shahidar = User::factory()->create();
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->shahidar->shahidarAreas()->attach($area);
        $this->cx = User::factory()->create(['name' => 'সেবা']);
        $this->cx->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());
        $this->customer = Customer::factory()->create(['area_id' => $area->id, 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        $this->pairAllowingShared($this->customer, $this->kitchen, $this->shahidar, $this->admin);
    }

    private function pushed(int $userId): bool
    {
        return AppNotification::where('user_id', $userId)->exists();
    }

    public function test_a_cook_off_today_and_tomorrow_reach_customer_experience_not_the_area_manager(): void
    {
        $this->travelTo(Carbon::parse('2026-11-24 06:30', 'Asia/Dhaka'));
        app(CookActions::class)->off($this->kitchen, MealSlot::Lunch);
        $issue = CxIssue::sole();
        $this->assertSame(['cook_off', 'open'], [$issue->kind, $issue->status]);
        $this->assertStringContainsString($this->customer->user->name, $issue->body);
        $this->assertTrue($this->pushed($this->cx->id));
        $this->assertFalse($this->pushed($this->shahidar->id));

        $this->travelTo(Carbon::parse('2026-11-24 16:00', 'Asia/Dhaka'));
        app(CookDay::class)->setTomorrow($this->kitchen, false, $this->kitchen->user);
        $this->assertSame(2, CxIssue::where('kind', 'cook_off')->count());
    }

    public function test_a_customer_skipping_tomorrow_is_a_problem_to_call_about(): void
    {
        $this->actingAs($this->customer->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();
        $issue = CxIssue::sole();
        $this->assertSame(['skip', 'open'], [$issue->kind, $issue->status]);
        // Changing her mind again does not add a second row.
        $this->actingAs($this->customer->user, 'sanctum')->putJson('/api/v1/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false])->assertOk();
        $this->assertSame(1, CxIssue::count());
    }

    public function test_customer_experience_closes_it_and_admins_hear_of_ones_left_open(): void
    {
        $issue = CxIssues::raise('skip', 'রহিম আজ দুপুরে খাবেন না', null, ['customer_id' => $this->customer->id]);

        $this->actingAs($this->cx);
        Livewire::test(ManageCxIssues::class)->assertOk()->assertSee('রহিম আজ দুপুরে খাবেন না')
            ->callTableAction('handle', $issue, ['note' => 'ফোন করেছি, অফিসে মিটিং'])->assertHasNoTableActionErrors();
        $this->assertSame(['handled', $this->cx->id], [$issue->fresh()->status, $issue->fresh()->handled_by]);

        $late = CxIssues::raise('change', 'করিম অন্য খাবার চান');
        AppNotification::query()->delete();
        $this->travel(20)->minutes();
        $this->assertSame(0, CxIssues::escalate());
        $this->travel(11)->minutes();
        $this->assertSame(1, CxIssues::escalate());
        $this->assertSame(0, CxIssues::escalate()); // once
        $this->assertTrue($this->pushed($this->admin->id));
        $this->assertNotNull($late->fresh()->alerted_at);

        // The area manager has no way in.
        $this->actingAs($this->shahidar)->get('/admin/cx-issues')->assertForbidden();
    }

    public function test_nobody_gets_the_same_news_twice(): void
    {
        // Information only: nothing to chase.
        $skip = CxIssues::raise('skip', 'রহিম আজ দুপুরে খাবেন না');
        $this->travel(31)->minutes();
        AppNotification::query()->delete();
        $this->assertSame(0, CxIssues::escalate());
        $this->assertFalse($this->pushed($this->admin->id));
        $this->assertNotNull($skip->fresh()->alerted_at);

        // No Customer Experience: the admins were told at once, so no second push after 30 minutes.
        $this->cx->delete();
        AppNotification::query()->delete();
        CxIssues::raise('cook_off', 'রহিমা আজ রাঁধবেন না');
        $this->assertSame(1, AppNotification::where('user_id', $this->admin->id)->count());
        $this->travel(31)->minutes();
        $this->assertSame(0, CxIssues::escalate());
        $this->assertSame(1, AppNotification::where('user_id', $this->admin->id)->count());
    }
}
