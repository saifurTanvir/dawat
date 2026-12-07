<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendWebPush;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** F163: the nightly Drive backup reports to the admin's status page; a failed night tells the admins. */
class NightlyBackupStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_good_night_shows_and_a_failed_one_tells_the_admins(): void
    {
        Queue::fake();
        config(['services.webpush.public_key' => 'x', 'services.webpush.private_key' => 'y']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $this->get('/admin/status')->assertOk()->assertSee('এখনো কোনো কপি যায়নি');

        $this->artisan('ops:backup ok --size=3.1M --photos=4')->assertSuccessful();
        $this->get('/admin/status')->assertOk()->assertSee('✅ ঠিক আছে')->assertSee('ডেটাবেজ 3.1M');
        Queue::assertNotPushed(SendWebPush::class);

        $this->travel(1)->days();
        $this->artisan('ops:backup failed')->assertSuccessful();
        $this->assertFalse(AppSetting::get('backup_status')['ok']);
        $this->assertSame('3.1M', AppSetting::get('backup_status')['size']);
        $this->get('/admin/status')->assertOk()->assertSee('⛔ সমস্যা')->assertSee('শেষ চেষ্টা ব্যর্থ');
        Queue::assertPushed(SendWebPush::class);
    }
}
