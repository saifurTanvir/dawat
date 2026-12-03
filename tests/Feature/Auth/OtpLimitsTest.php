<?php

namespace Tests\Feature\Auth;

use App\Services\Otp\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner, 3 Dec: "Too Many Attempts." locked him out of staging. */
class OtpLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_per_ip_limit_answers_in_bangla(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/verify', ['phone' => '01712345678', 'code' => '000000']);
        }

        $this->postJson('/api/v1/auth/verify', ['phone' => '01712345678', 'code' => '000000'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'অনেকবার চেষ্টা করা হয়েছে। কিছুক্ষণ পরে আবার চেষ্টা করুন।');
    }

    public function test_staging_has_no_per_ip_limit_and_test_numbers_may_ask_again_at_once(): void
    {
        $this->app['env'] = 'staging';

        for ($i = 0; $i < 12; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/v1/auth/verify', ['phone' => '01712345678', 'code' => '000000'])->status());
        }

        $otp = app(OtpService::class);
        for ($i = 0; $i < 7; $i++) {
            $otp->request('01700000002');
        }
        $this->assertDatabaseCount('otp_codes', 7);
    }
}
