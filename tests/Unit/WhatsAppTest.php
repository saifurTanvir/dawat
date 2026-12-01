<?php

namespace Tests\Unit;

use App\Support\WhatsApp;
use Tests\TestCase;

/** WhatsApp links open the app on a phone, whatever way the number was written. */
class WhatsAppTest extends TestCase
{
    public function test_any_way_of_writing_a_number_becomes_8801(): void
    {
        foreach (['01712345678', '+8801712345678', '8801712345678', '+88 01712-345678', '০১৭১২৩৪৫৬৭৮', ' 017 1234 5678 '] as $written) {
            $this->assertSame('8801712345678', WhatsApp::number($written), $written);
        }
        $this->assertNull(WhatsApp::number(null));
        $this->assertNull(WhatsApp::number('  '));
    }

    public function test_a_phone_gets_the_app_link_and_a_computer_the_web_page(): void
    {
        $this->assertSame('whatsapp://send?phone=8801712345678&text=%E0%A6%B9%E0%A7%8D%E0%A6%AF%E0%A6%BE%E0%A6%81', WhatsApp::url('+88 01712-345678', 'হ্যাঁ', onPhone: true));
        $this->assertSame('https://api.whatsapp.com/send?phone=8801712345678', WhatsApp::url('01712345678', onPhone: false));
        $this->assertNull(WhatsApp::url(null));
    }

    public function test_the_device_is_read_from_the_browser(): void
    {
        $this->app['request']->headers->set('User-Agent', 'Mozilla/5.0 (Linux; Android 14; SM-A146B) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36');
        $this->assertStringStartsWith('whatsapp://send?phone=88017', WhatsApp::url('01712345678'));
        $this->assertSame('', WhatsApp::targetAttr());

        $this->app['request']->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131 Safari/537.36');
        $this->assertStringStartsWith('https://api.whatsapp.com/send?phone=88017', WhatsApp::url('01712345678'));
        $this->assertStringContainsString('_blank', WhatsApp::targetAttr());
    }
}
