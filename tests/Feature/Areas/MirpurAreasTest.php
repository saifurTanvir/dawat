<?php

namespace Tests\Feature\Areas;

use App\Models\Area;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner (30 Dec, F258): Mirpur (Kazipara and the rest) is offered when a customer is added. */
class MirpurAreasTest extends TestCase
{
    use RefreshDatabase;

    public function test_mirpur_is_offered_for_new_customers(): void
    {
        $offered = Area::customerOptions();
        foreach (['কাজীপাড়া', 'মিরপুর ১০', 'শেওড়াপাড়া', 'পল্লবী'] as $name) {
            $this->assertContains($name, $offered, "$name is offered");
        }
        $this->assertGreaterThan(0, Area::where('slug', 'kazipara')->value('delivery_fee_paisa') ?? 1);
    }
}
