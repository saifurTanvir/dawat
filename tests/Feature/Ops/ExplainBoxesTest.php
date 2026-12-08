<?php

namespace Tests\Feature\Ops;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExplainBoxesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_runs_without_a_match(): void
    {
        $this->artisan('ops:explain-boxes', ['cook' => 'নেই'])->expectsOutputToContain('BOX: no kitchen matches')->assertSuccessful();
    }
}
