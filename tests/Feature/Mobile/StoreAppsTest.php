<?php

namespace Tests\Feature\Mobile;

use App\Http\Controllers\Api\V1\AppController;
use App\Jobs\SendFcmPush;
use App\Models\CxIssue;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\Fcm;
use App\Services\Push\Push;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Owner (24 Dec): what the store apps need from the server. */
class StoreAppsTest extends TestCase
{
    use RefreshDatabase;

    private function serviceAccount(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);

        return base64_encode(json_encode(['project_id' => 'dawat-test', 'client_email' => 'push@dawat-test.iam.gserviceaccount.com', 'private_key' => $pem]));
    }

    public function test_the_app_registers_its_phone_and_gets_notifications_for_its_own_side(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u, 'sanctum')->postJson('/api/v1/push/device', ['token' => 'tok-customer', 'app' => 'customer', 'platform' => 'android'])->assertOk();
        $this->actingAs($u, 'sanctum')->postJson('/api/v1/push/device', ['token' => 'tok-customer', 'app' => 'customer', 'platform' => 'android'])->assertOk(); // again: one row
        $this->actingAs($u, 'sanctum')->postJson('/api/v1/push/device', ['token' => 'tok-cook', 'app' => 'cook', 'platform' => 'ios'])->assertOk();
        $this->assertSame(2, DeviceToken::count());

        config(['services.fcm.service_account' => $this->serviceAccount()]);
        $gone = false;
        Http::fake(function ($r) use (&$gone) {
            if (str_contains($r->url(), 'oauth2')) {
                return Http::response(['access_token' => 'at']);
            }

            return $gone ? Http::response(['error' => ['status' => 'UNREGISTERED']], 404) : Http::response(['name' => 'projects/dawat-test/messages/1']);
        });
        $this->assertSame(1, Fcm::send($u->id, 'আজকের মেনু', 'দুপুরে ভাত-মাছ', '/cook'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === 'tok-cook' && $r['message']['data']['url'] === '/cook');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === 'tok-customer');

        // a removed app's token goes
        $gone = true;
        $this->assertSame(0, Fcm::send($u->id, 't', 'b', '/'));
        $this->assertFalse(DeviceToken::where('token', 'tok-customer')->exists());

        $this->actingAs($u, 'sanctum')->deleteJson('/api/v1/push/device', ['app' => 'cook'])->assertOk();
        $this->assertSame(0, DeviceToken::count());
    }

    public function test_every_notification_also_goes_to_the_store_apps(): void
    {
        Queue::fake();
        $u = User::factory()->create();
        Push::toUser($u, 'a', 'b', '/orders');
        Queue::assertNotPushed(SendFcmPush::class); // no Firebase key yet, no phones: nothing

        config(['services.fcm.service_account' => $this->serviceAccount()]);
        DeviceToken::create(['user_id' => $u->id, 'token' => 't', 'token_hash' => hash('sha256', 't'), 'app' => 'customer', 'platform' => 'android']);
        Push::toUser($u, 'a', 'b', '/orders');
        Queue::assertPushed(SendFcmPush::class, fn ($j) => $j->userId === $u->id && $j->url === '/orders');
        $this->assertSame(['customer', 'cook', 'delivery'], [DeviceToken::appFor('/regular'), DeviceToken::appFor('/cook/money'), DeviceToken::appFor('/shahidar')]);
    }

    public function test_live_update_gives_the_newest_screens_to_apps_that_can_take_them(): void
    {
        $dir = AppController::bundlesDir('customer');
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/latest.json", json_encode(['version' => '20261224100000', 'file' => '20261224100000.zip', 'native_min' => '1.0']));
        file_put_contents("$dir/20261224100000.zip", 'zip');
        try {
            $this->postJson('/api/v1/app-update/customer', ['version_name' => 'builtin', 'version_build' => '1.0'])
                ->assertOk()->assertJson(['version' => '20261224100000'])->assertJsonPath('url', url('app-bundles/customer/20261224100000.zip'))
                ->assertJsonPath('checksum', hash('sha256', 'zip')); // the app refuses a bundle without it
            $this->postJson('/api/v1/app-update/customer', ['version_name' => '20261224100000', 'version_build' => '1.0'])
                ->assertJson(['error' => 'no_new_version_available']);
            $this->postJson('/api/v1/app-update/customer', ['version_name' => 'builtin', 'version_build' => '0.9'])
                ->assertJson(['error' => 'no_new_version_available']); // too old an app build
            $this->postJson('/api/v1/app-update/nope', [])->assertNotFound();
        } finally {
            File::deleteDirectory(public_path('app-bundles'));
        }
    }

    public function test_settings_cross_origin_and_account_deletion(): void
    {
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonStructure(['contact']);
        // the apps' own origins may call the API
        $this->withHeaders(['Origin' => 'https://localhost', 'Access-Control-Request-Method' => 'POST'])
            ->options('/api/v1/auth/otp')->assertHeader('Access-Control-Allow-Origin');

        $u = User::factory()->create(['name' => 'রাহেলা']);
        $token = $u->createToken('app')->plainTextToken;
        DeviceToken::create(['user_id' => $u->id, 'token' => 't', 'token_hash' => hash('sha256', 't'), 'app' => 'customer', 'platform' => 'ios']);
        $this->withToken($token)->postJson('/api/v1/me/delete-request')->assertOk();
        $this->assertNotNull($u->fresh()->deletion_requested_at);
        $this->assertSame(0, $u->tokens()->count());
        $this->assertSame(0, DeviceToken::count());
        $this->assertSame('account_delete', CxIssue::sole()->kind);
    }
}
