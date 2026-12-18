<?php

namespace Tests\Feature\Calls;

use App\Filament\Resources\CallRecordings\Pages\ManageCallRecordings;
use App\Models\CallRecording;
use App\Models\User;
use App\Services\Calls\CallsNight;
use App\Services\Calls\DriveRecordings;
use App\Services\Calls\Transcriber;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CallRecordingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_number_and_time_are_read_from_recorder_file_names(): void
    {
        $g = CallRecording::guessFromName('Call recording +8801712345678_20261215_143012.m4a');
        $this->assertSame('01712345678', $g['phone']);
        $this->assertSame('2026-12-15 14:30', $g['at']->timezone('Asia/Dhaka')->format('Y-m-d H:i'));

        $g = CallRecording::guessFromName('01915452526 2026-12-15 09-05-00.mp3');
        $this->assertSame('01915452526', $g['phone']);

        $this->assertNull(CallRecording::guessFromName('voice note.ogg')['phone']);
    }

    public function test_page_opens_and_nothing_runs_without_the_model(): void
    {
        $admin = User::factory()->admin()->create();
        CallRecording::create(['path' => 'calls/x.m4a', 'original_name' => 'x.m4a']);
        config(['services.whisper.dir' => '/nonexistent']);

        $this->actingAs($admin);
        Livewire::test(ManageCallRecordings::class)->assertOk()->assertSee('রাতের কাজ (ড্রাইভ থেকে আনা, লেখায় বদলানো) এখন বন্ধ');
        CallsNight::set(true);
        Livewire::test(ManageCallRecordings::class)->assertOk()->assertSee('স্পিচ মডেল এখনো সার্ভারে বসানো হয়নি');

        $this->artisan('calls:transcribe')->assertSuccessful();
        $this->assertSame('waiting', CallRecording::first()->status);
    }

    public function test_new_drive_recordings_are_fetched_once_with_number_and_time(): void
    {
        $pk = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($pk, $pem);
        $this->assertNull(DriveRecordings::save(json_encode([
            'type' => 'service_account', 'client_email' => 'calls@dawat.iam.gserviceaccount.com',
            'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]), 'https://drive.google.com/drive/folders/1d4-24EYL5bKB-2Oh9IeGiJ7yaXED9aJ-'));

        Storage::fake('local');
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'T']),
            'www.googleapis.com/drive/v3/files?*' => Http::sequence()
                ->push(['files' => []]) // sub-folders
                ->push(['files' => [['id' => 'F1', 'name' => '01685-284290(01685284290)_20261215003214.mp3', 'mimeType' => 'audio/mpeg']]])
                ->push(['files' => []])
                ->push(['files' => [['id' => 'F1', 'name' => '01685-284290(01685284290)_20261215003214.mp3', 'mimeType' => 'audio/mpeg']]]),
            'www.googleapis.com/drive/v3/files/F1*' => Http::response('ID3audio'),
        ]);

        $r = app(DriveRecordings::class)->pull();
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['new']);
        $rec = CallRecording::firstOrFail();
        $this->assertSame('01685284290', $rec->phone);
        $this->assertSame('F1', $rec->drive_file_id);

        $this->assertSame(0, app(DriveRecordings::class)->pull()['new']);
        $this->assertSame(1, CallRecording::count());
    }

    public function test_listen_link_plays_the_audio_for_admins_not_the_app_page(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('calls/a.mp3', 'ID3audio');
        $rec = CallRecording::create(['path' => 'calls/a.mp3', 'original_name' => 'a.mp3']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.call-recordings.audio', $rec))->assertOk();
        $this->actingAs(User::factory()->create())
            ->get(route('admin.call-recordings.audio', $rec))->assertForbidden();
    }

    public function test_a_failed_run_shows_the_real_reason_and_can_go_back_in_the_queue(): void
    {
        $log = "whisper_init_from_file_with_params_no_state: loading model from '/w/ggml-small-q5_1.bin'\nwhisper_model_load: loading model\n"
            ."/var/www/dawat/shared/whisper/whisper-cli: /lib/x86_64-linux-gnu/libstdc++.so.6: version `GLIBCXX_3.4.32' not found (required by /var/www/dawat/shared/whisper/whisper-cli)\n";
        $this->assertStringContainsString("GLIBCXX_3.4.32' not found", Transcriber::reason($log));

        $dir = sys_get_temp_dir().'/whisper-'.uniqid();
        mkdir($dir);
        foreach (['READY', 'whisper-cli', 'ffmpeg', 'ggml-small-q5_1.bin'] as $f) {
            touch("$dir/$f");
        }
        chmod("$dir/whisper-cli", 0755);
        chmod("$dir/ffmpeg", 0755);
        config(['services.whisper.dir' => $dir]);
        $rec = CallRecording::create(['path' => 'calls/y.m4a', 'original_name' => 'y.m4a']);
        $rec->forceFill(['status' => 'failed', 'error' => 'লেখা যায়নি: x'])->save();

        $this->artisan('calls:transcribe', ['--retry-failed' => true, '--limit' => 0])->assertSuccessful();
        $this->assertSame(['waiting', null], [$rec->fresh()->status, $rec->fresh()->error]);
    }

    public function test_transcripts_are_written_to_the_drive_text_file_for_the_morning_report(): void
    {
        $pk = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($pk, $pem);
        DriveRecordings::save(json_encode([
            'type' => 'service_account', 'client_email' => 'calls@dawat.iam.gserviceaccount.com',
            'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]), '1d4-24EYL5bKB-2Oh9IeGiJ7yaXED9aJ-');
        CallRecording::create(['path' => 'calls/a.mp3', 'original_name' => 'a.mp3', 'phone' => '01685284290', 'status' => 'done',
            'transcript' => 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি', 'seconds' => 95, 'called_at' => now()->subHours(10)]);
        CallRecording::create(['path' => 'calls/b.mp3', 'original_name' => 'b.mp3', 'status' => 'waiting', 'called_at' => now()->subHours(9)]);
        CallRecording::create(['path' => 'calls/c.mp3', 'original_name' => 'c.mp3', 'status' => 'done', 'transcript' => 'পুরনো', 'called_at' => now()->subDays(20)]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'T']),
            'www.googleapis.com/drive/v3/files?*' => Http::response(['files' => [['id' => 'TXT', 'name' => 'call-transcripts.txt']]]),
            'www.googleapis.com/upload/drive/v3/files/TXT*' => Http::response(['id' => 'TXT']),
        ]);
        $this->artisan('calls:transcripts-to-drive')->expectsOutput('written: 1 calls')->assertSuccessful();

        Http::assertSent(fn ($req) => str_contains($req->url(), 'upload/drive/v3/files/TXT') && $req->method() === 'PATCH'
            && str_contains($req->body(), '01685284290 · 1:35 মিনিট') && str_contains($req->body(), 'দাওয়াত থেকে বলছি')
            && ! str_contains($req->body(), 'পুরনো'));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'oauth2') && str_contains(base64_decode(strtr(explode('.', $req['assertion'])[1], '-_', '+/')), 'auth\\/drive"'));
        $this->assertNull(DriveRecordings::status()['text_error']);
    }

    public function test_missing_text_file_is_shown_on_the_page(): void
    {
        $pk = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($pk, $pem);
        DriveRecordings::save(json_encode(['type' => 'service_account', 'client_email' => 'c@x.iam.gserviceaccount.com', 'private_key' => $pem]), '1d4-24EYL5bKB-2Oh9IeGiJ7yaXED9aJ-');
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'T']), 'www.googleapis.com/drive/v3/files?*' => Http::response(['files' => []])]);

        $this->assertFalse(app(DriveRecordings::class)->pushTranscripts()['ok']);
        $this->assertStringContainsString('call-transcripts.txt নেই', DriveRecordings::status()['text_error']);
    }

    public function test_night_call_work_is_off_until_an_admin_turns_it_on(): void
    {
        $this->assertFalse(CallsNight::on());
        $calls = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'calls:'));
        $this->assertCount(4, $calls);
        $this->assertTrue($calls->every(fn ($e) => ! $e->filtersPass($this->app)));

        CallsNight::set(true); // (transcribe also keeps its own 00:15–06:59 window)
        $this->assertTrue($calls->reject(fn ($e) => str_contains((string) $e->command, 'calls:transcribe '))->every(fn ($e) => $e->filtersPass($this->app)));
    }
}
