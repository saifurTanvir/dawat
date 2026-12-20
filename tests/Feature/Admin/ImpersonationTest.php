<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Filament\Resources\Shahidars\Pages\ManageShahidars;
use App\Filament\Resources\Shahidars\Pages\ViewShahidar;
use App\Jobs\SendWebPush;
use App\Models\Customer;
use App\Models\Impersonation;
use App\Models\ImpersonationAction;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Admin\Impersonate;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** F51: opening the app as someone else — who may, what is logged, who is told. */
class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $shahidar;

    private Kitchen $kitchen;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.webpush.public_key' => 'x', 'services.webpush.private_key' => 'y']);
        $this->admin = User::factory()->admin()->create(['name' => 'রাশেদ']);
        $this->kitchen = Kitchen::factory()->approved()->create();
        $this->shahidar = User::factory()->create(['name' => 'করিম']);
        $this->shahidar->assignRole(Roles::SHAHIDAR);
        $this->customer = Customer::factory()->create(['area_id' => $this->kitchen->area_id]);
        Pairing::create(['customer_id' => $this->customer->id, 'kitchen_id' => $this->kitchen->id, 'shahidar_id' => $this->shahidar->id, 'started_at' => now()]);
    }

    private function claim(string $url): string
    {
        return $this->postJson('/api/v1/impersonate/claim', ['code' => basename((string) parse_url($url, PHP_URL_PATH))])->assertOk()->json('token');
    }

    public function test_who_may_open_whose_app(): void
    {
        $this->assertTrue(Impersonate::canOpen($this->admin, $this->customer->user));
        $this->assertTrue(Impersonate::canOpen($this->admin, $this->kitchen->user));
        $this->assertFalse(Impersonate::canOpen($this->admin, User::factory()->admin()->create()));

        // A shahidar: their own cooks only, never customers.
        $this->assertTrue(Impersonate::canOpen($this->shahidar, $this->kitchen->user));
        $this->assertFalse(Impersonate::canOpen($this->shahidar, $this->customer->user));
        $this->assertFalse(Impersonate::canOpen($this->shahidar, Kitchen::factory()->approved()->create()->user));
    }

    /** Owner (21 Dec): a team member who is also an area manager — opened as an area manager only, without their admin powers. */
    public function test_a_team_member_who_is_an_area_manager_opens_as_an_area_manager_only(): void
    {
        $boss = User::factory()->admin()->create(['name' => 'সাইফুর']);
        $boss->assignRole(Roles::SHAHIDAR);
        $boss->forceFill(['all_areas' => true])->save();
        $this->assertTrue(Impersonate::canOpen($this->admin, $boss, 'shahidar'));
        $this->assertFalse(Impersonate::canOpen($this->admin, $boss));             // not as himself
        $this->assertFalse(Impersonate::canOpen($this->admin, $boss, 'customer'));
        $this->assertFalse(Impersonate::canOpen($boss, $boss, 'shahidar'));
        $this->assertFalse(Impersonate::canOpen($this->shahidar, $boss, 'shahidar'));
        $this->assertFalse(Impersonate::canOpen($this->admin, User::factory()->admin()->create(), 'shahidar')); // not an area manager

        $token = $this->claim(app(Impersonate::class)->start($this->admin, $boss, 'shahidar'));
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.roles', ['shahidar']);
        $this->withToken($token)->getJson('/api/v1/shahidar/today')->assertOk();
        // a customer not his: an admin could change their day, an area manager cannot
        $other = Customer::factory()->create();
        $this->withToken($token)->postJson("/api/v1/shahidar/customers/{$other->id}/override", ['day' => 'tomorrow', 'meal_slot' => 'lunch', 'taking' => false, 'reason' => 'পরীক্ষা'])
            ->assertNotFound(); // as for any area manager it is not his
        $this->assertNull(MealChoice::where('customer_id', $other->id)->first());
        // his own login is untouched afterwards
        User::actFully();
        $this->assertTrue($boss->fresh()->hasRole(Roles::ADMIN));
        $this->assertTrue($boss->fresh()->isTeam());
    }

    public function test_the_person_is_told_the_link_works_once_and_changes_are_logged(): void
    {
        Queue::fake();
        $url = app(Impersonate::class)->start($this->admin, $this->kitchen->user);
        $token = $this->claim($url);
        $this->postJson('/api/v1/impersonate/claim', ['code' => basename((string) parse_url($url, PHP_URL_PATH))])->assertUnprocessable();
        Queue::assertPushed(SendWebPush::class, fn ($j) => $j->userId === $this->kitchen->user_id && str_contains($j->title, 'দাওয়াত টিম (রাশেদ)'));

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertJsonPath('data.id', $this->kitchen->user_id)
            ->assertJsonPath('data.impersonation.by', 'দাওয়াত টিম (রাশেদ)');

        $this->withToken($token)->putJson('/api/v1/me/contact-hours', ['from' => '10:00', 'to' => '18:00', 'prefer' => 'any'])->assertOk();
        $this->assertSame('কখন ফোন করা যাবে', ImpersonationAction::sole()->label());

        // Their phone's notifications and contact number stay theirs.
        $this->withToken($token)->postJson('/api/v1/push/subscribe', ['endpoint' => 'https://x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertForbidden();

        $this->withToken($token)->postJson('/api/v1/impersonate/end')->assertOk();
        Queue::assertPushed(SendWebPush::class, fn ($j) => $j->userId === $this->kitchen->user_id && str_contains($j->body, 'কখন ফোন করা যাবে'));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_sessions_end_after_thirty_minutes(): void
    {
        $token = $this->claim(app(Impersonate::class)->start($this->admin, $this->customer->user));
        $this->travel(31)->minutes();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_shahidar_opens_their_cooks_app_from_the_kitchen_page(): void
    {
        $url = $this->actingAs($this->shahidar, 'sanctum')->postJson("/api/v1/shahidar/kitchens/{$this->kitchen->id}/view-as")->assertOk()->json('url');
        $this->app['auth']->forgetGuards();
        $token = $this->claim($url);
        $this->withToken($token)->getJson('/api/v1/me')->assertJsonPath('data.impersonation.by', 'এলাকা ম্যানেজার করিম');
        $this->assertSame('shahidar', Impersonation::sole()->actor_role);
    }

    public function test_admin_button_and_log(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ViewKitchen::class, ['record' => $this->kitchen->id])->callAction('viewAs')->assertNotified();
        $this->assertSame(1, Impersonation::count());
        $this->postJson('/api/v1/impersonate/claim', ['code' => str_repeat('a', 40)])->assertUnprocessable();
    }

    public function test_admin_opens_an_area_managers_app_from_his_page_and_from_the_list(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ViewShahidar::class, ['record' => $this->shahidar->id])->callAction('viewAs')->assertNotified();
        Livewire::test(ManageShahidars::class)->callTableAction('viewAs', $this->shahidar)->assertNotified();
        $this->assertSame(2, Impersonation::where('target_id', $this->shahidar->id)->count());
    }

    public function test_the_side_opened_follows_the_page_it_came_from(): void
    {
        // Owner, 8 Dec: one number, both a cook and a customer — the customer's page opens the customer app.
        $imp = app(Impersonate::class);
        $this->assertStringEndsWith('?as=customer', $imp->start($this->admin, $this->kitchen->user, 'customer'));
        $this->assertStringEndsWith('?as=cook', $imp->start($this->admin, $this->kitchen->user, 'cook'));
        $this->assertStringNotContainsString('?as=', $imp->start($this->admin, $this->kitchen->user, 'boss'));
        $this->assertStringNotContainsString('?as=', $imp->start($this->admin, $this->kitchen->user));
    }
}
