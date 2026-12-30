<?php

namespace Tests\Feature\Ads;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PriceFrom200Test extends TestCase
{
    use RefreshDatabase;

    public function test_customer_bot_facts_and_office_form_say_200(): void
    {
        $bodies = DB::table('bot_facts')->whereIn('audience', ['customer', 'all'])->pluck('body')->implode("\n");
        $this->assertDoesNotMatchRegularExpression('/(১১০|১২০|১৩০|১৭০) টাকা থেকে/u', $bodies);
        $this->assertStringContainsString('২০০ টাকা থেকে', $bodies);

        $this->get('/office')->assertOk()->assertSee('খাবার ২০০ টাকা থেকে')->assertDontSee('১৭০ টাকা থেকে');
    }
}
