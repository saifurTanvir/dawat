<?php

namespace Tests\Feature\Auth;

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

        $this->seed(RoleSeeder::class);
        User::factory()->create(['phone' => '01399999901'])->assignRole(Roles::ADMIN);
        $this->assertNotNull(StoreReview::save(true, '01399999901', '246810', null));
        $this->assertFalse(StoreReview::accepts('01399999901', '246810'));
    }
}
