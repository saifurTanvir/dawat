<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner (26 Dec, F244): the Android app from our own site until the Play Store has it. */
class AppDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_nothing_until_the_workflow_puts_an_apk(): void
    {
        Storage::fake('local');
        $this->getJson('/app/android/customer.json')->assertOk()->assertJson(['android' => null]);
        $this->get('/app/android/customer.apk')->assertNotFound();
    }

    public function test_the_apk_downloads_with_its_size_and_version(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('app-downloads/dawat-customer.apk', str_repeat('x', 2 * 1048576));
        Storage::disk('local')->put('app-downloads/dawat-customer.json', '{"version":"1.0 (12)","built_at":"2026-12-26 12:00"}');

        $this->getJson('/app/android/customer.json')->assertOk()
            ->assertJsonPath('android.size_mb', 2)->assertJsonPath('android.version', '1.0 (12)')
            ->assertJsonPath('android.url', url('/app/android/customer.apk'));
        $this->get('/app/android/customer.apk')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
            ->assertDownload('dawat-customer.apk');
        $this->get('/app/android/other.apk')->assertNotFound();
    }

    public function test_the_play_store_bundle_downloads_for_play_console(): void
    {
        Storage::fake('local');
        $this->get('/app/android/cook.aab')->assertNotFound();
        Storage::disk('local')->put('app-downloads/dawat-cook.aab', 'bundle');

        $this->get('/app/android/cook.aab')->assertOk()->assertDownload('dawat-cook.aab')
            ->assertHeader('Access-Control-Allow-Origin', 'https://play.google.com');
        $this->get('/app/android/other.aab')->assertNotFound();
    }
}
