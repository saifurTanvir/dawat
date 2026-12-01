<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Filament\Tables\PhoneColumn;
use App\Models\Kitchen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Tapping a phone in an admin list offers a direct call or WhatsApp. */
class PhoneColumnTest extends TestCase
{
    use RefreshDatabase;

    public function test_buttons_call_and_whatsapp_the_number(): void
    {
        $html = (string) PhoneColumn::buttons('01712345678');

        $this->assertStringContainsString('href="tel:+8801712345678"', $html);
        $this->assertStringContainsString('href="https://wa.me/8801712345678"', $html);
        $this->assertStringContainsString('সরাসরি কল', $html);
        $this->assertNull(PhoneColumn::buttons(null));
    }

    public function test_tapping_a_cooks_phone_in_the_list_opens_call_and_whatsapp(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $kitchen = Kitchen::factory()->create();
        $kitchen->user->update(['phone' => '01712345678']);

        $page = Livewire::test(ListKitchens::class)
            ->mountTableAction('contact_user_phone', $kitchen);

        $html = (string) $page->instance()->getMountedAction()->getModalContent();
        $this->assertStringContainsString('tel:+8801712345678', $html);
        $this->assertStringContainsString('https://wa.me/8801712345678', $html);
    }
}
