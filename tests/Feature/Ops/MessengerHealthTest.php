<?php

namespace Tests\Feature\Ops;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_prints_counts_only(): void
    {
        $this->artisan('ops:messenger-health')
            ->expectsOutputToContain('MSGR: waiting for answer: 0')
            ->assertSuccessful();
    }
}
