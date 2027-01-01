<?php

namespace Tests\Feature\Auth;

use App\Enums\KitchenStatus;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Otp\OtpSender;
use App\Support\Roles;
use App\Support\StoreReview;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F237: the store reviewers' number signs in with the admin's fixed code, without an SMS. */
class StoreReviewLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_the_review_number_signs_in_with_the_fixed_code_and_no_sms(): void
    {
        $sender = $this->mock(OtpSender::class);
        $sender->shouldNotReceive('send');
        $this->assertNull(StoreReview::save(true, '01899999901', '246810', null));

        $this->postJson('/api/v1/auth/otp', ['phone' => '01899999901'])->assertAccepted();
        $this->postJson('/api/v1/auth/verify', ['phone' => '01899999901', 'code' => '111111'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/verify', ['phone' => '01899999901', 'code' => '246810'])->assertOk()->assertJsonStructure(['token']);
        // and again later — the code does not get used up
        $this->postJson('/api/v1/auth/verify', ['phone' => '01899999901', 'code' => '246810'])->assertOk();
    }

    public function test_off_or_for_a_team_member_it_does_nothing(): void
    {
        StoreReview::save(false, '01899999901', '246810', null);
        $this->assertFalse(StoreReview::accepts('01899999901', '246810'));

        User::factory()->create(['phone' => '01399999901'])->assignRole(Roles::ADMIN);
        $this->assertNotNull(StoreReview::save(true, '01399999901', '246810', null));
        $this->assertFalse(StoreReview::accepts('01399999901', '246810'));
    }

    public function test_the_review_number_is_also_a_demo_cook_and_area_manager_with_nobody_real(): void
    {
        $real = Area::factory()->create();
        $this->assertNull(StoreReview::save(true, '01899999901', '246810', null));

        $u = User::where('phone', '01899999901')->sole();
        $this->assertTrue($u->hasRole(Roles::COOK) && $u->hasRole(Roles::SHAHIDAR) && $u->hasRole(Roles::BUYER));
        $this->assertFalse($u->isTeam());
        $demo = Area::where('slug', StoreReview::DEMO_AREA)->sole();
        $this->assertFalse($demo->is_active);
        $this->assertFalse($demo->for_customers);
        $this->assertSame([$demo->id], $u->shahidarAreas()->pluck('areas.id')->all());
        $this->assertSame(KitchenStatus::Approved, $u->kitchen->status);
        $this->assertSame($demo->id, $u->kitchen->area_id);
        $this->assertTrue(StoreReview::accepts('01899999901', '246810')); // his demo area-manager role doesn't lock him out

        // the cook and delivery screens open, with only the demo in them
        $u->refresh();
        $this->actingAs($u, 'sanctum')->getJson('/api/v1/my/day')->assertOk();
        foreach (['today', 'people', 'cash', 'boxes'] as $page) {
            $this->actingAs($u, 'sanctum')->getJson('/api/v1/shahidar/'.$page)->assertOk();
        }
        $people = $this->actingAs($u, 'sanctum')->getJson('/api/v1/shahidar/people')->json();
        $this->assertStringNotContainsString((string) $real->name, json_encode($people, JSON_UNESCAPED_UNICODE));

        // saving again changes nothing
        StoreReview::save(true, '01899999901', '', null);
        $this->assertSame(1, Area::where('slug', StoreReview::DEMO_AREA)->count());
        $this->assertSame(1, Kitchen::where('user_id', $u->id)->count());

        // a real area manager still can't be the review number
        $am = User::factory()->create(['phone' => '01499999902']);
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->sync([$real->id]);
        $this->assertNotNull(StoreReview::save(true, '01499999902', '246810', null));
        $this->assertFalse(StoreReview::accepts('01499999902', '246810'));
    }
}
