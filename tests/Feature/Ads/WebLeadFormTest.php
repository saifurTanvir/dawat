<?php

namespace Tests\Feature\Ads;

use App\Models\FormLead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebLeadFormTest extends TestCase
{
    use RefreshDatabase;

    private function submit(array $over = [])
    {
        return $this->post('/office', $over + [
            'name' => 'রাকিব', 'phone' => '+8801712345678', 'area' => 'গুলশান ১ / ২',
            'office' => 'কনফিডেন্স টাওয়ার', 'people' => '২–৫ জন', 'when' => 'কাল', 'src' => 'wa',
        ]);
    }

    public function test_the_page_opens(): void
    {
        $this->get('/office?src=wa')->assertOk()->assertSee('অফিসে দুপুরে ঘরের খাবার')->assertSee('বাড্ডা / শাহজাদপুর');
    }

    public function test_a_filled_form_becomes_a_lead_like_meta(): void
    {
        $this->submit()->assertRedirect(route('lead.thanks'));

        $l = FormLead::firstOrFail();
        $this->assertSame('01712345678', $l->phone);
        $this->assertSame('গুলশান ১ / ২', $l->area);
        $this->assertFalse($l->outside);
        $this->assertSame('২–৫ জন', $l->people);
        $this->assertSame('কাল', $l->start_when);
        $this->assertSame('কনফিডেন্স টাওয়ার', $l->office);
        $this->assertSame('WhatsApp', $l->campaign_name);
        $this->assertSame('new', $l->status);
        $this->assertStringStartsWith('web-', $l->meta_lead_id);
    }

    public function test_same_number_twice_a_day_is_one_lead_and_bots_are_ignored(): void
    {
        $this->submit();
        $this->submit();
        $this->submit(['phone' => '01812345678', 'website' => 'spam']);

        $this->assertSame(1, FormLead::count());
    }

    public function test_bad_number_is_refused(): void
    {
        $this->submit(['phone' => '12345'])->assertSessionHasErrors('phone');
        $this->assertSame(0, FormLead::count());
    }
}
