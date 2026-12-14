<?php

namespace Tests\Feature\Settings;

use App\Filament\Pages\ContactInfoPage;
use App\Models\BotFact;
use App\Models\User;
use App\Support\AdminFeatures;
use App\Support\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactInfoTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_come_from_config_until_an_admin_saves(): void
    {
        $this->assertSame(config('dawat.contact.phone'), Contact::phone());
        $this->assertSame(Contact::phone(), Contact::whatsapp());
        $this->assertSame(config('dawat.contact.email'), Contact::email());
    }

    public function test_saving_changes_site_app_login_help_and_bot_at_once(): void
    {
        $errors = Contact::save(['phone' => '০১৭১১ ২২২৩৩৩', 'whatsapp' => '', 'email' => 'Team@Dawat.cloud', 'facebook_page_url' => 'https://www.facebook.com/dawatpage', 'facebook_url' => '']);
        $this->assertSame([], $errors);

        $this->assertSame('01711222333', Contact::phone());
        $this->assertSame('01711222333', Contact::whatsapp());
        $this->assertSame('team@dawat.cloud', Contact::email());

        $this->get('/about')->assertOk()->assertSee('০১৭১১২২২৩৩৩')->assertSee('mailto:team@dawat.cloud', false)->assertSee('https://www.facebook.com/dawatpage', false);
        $this->get('/')->assertOk()->assertSee('"phone":"01711222333"', false)->assertSee('"telephone":"+8801711222333"', false);
        $this->get('/privacy')->assertOk()->assertSee('team@dawat.cloud');

        BotFact::create(['audience' => 'all', 'topic' => 'ফোন', 'body' => 'ফোন করুন {{contact_phone}}', 'is_active' => true, 'sort_order' => 1]);
        $this->assertStringContainsString('ফোন করুন 01711222333', BotFact::promptText());

        Contact::save(['phone' => '01811000000', 'whatsapp' => '01911000000', 'email' => 'hello@dawat.cloud']);
        $this->assertStringContainsString('ফোন করুন 01811000000', BotFact::promptText());
        $this->assertSame('01911000000', Contact::whatsapp());
        $this->assertStringStartsWith('https://wa.me/8801911000000', Contact::whatsappUrl());
    }

    public function test_bad_input_is_refused(): void
    {
        $errors = Contact::save(['phone' => '123', 'whatsapp' => 'abc', 'email' => 'nope', 'facebook_page_url' => 'http://x']);
        $this->assertCount(4, $errors);
        $this->assertSame(config('dawat.contact.phone'), Contact::phone());
    }

    public function test_only_admins_open_the_page(): void
    {
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->create();
        $staff->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());

        $this->assertTrue(AdminFeatures::allows(ContactInfoPage::class, $admin));
        $this->assertFalse(AdminFeatures::allows(ContactInfoPage::class, $staff));
        $this->actingAs($admin)->get('/admin/contact-info')->assertOk()->assertSee('যোগাযোগের তথ্য');
    }
}
