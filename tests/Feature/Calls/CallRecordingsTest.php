<?php

namespace Tests\Feature\Calls;

use App\Filament\Resources\CallRecordings\Pages\ManageCallRecordings;
use App\Models\CallRecording;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        Livewire::test(ManageCallRecordings::class)->assertOk()->assertSee('স্পিচ মডেল এখনো সার্ভারে বসানো হয়নি');

        $this->artisan('calls:transcribe')->assertSuccessful();
        $this->assertSame('waiting', CallRecording::first()->status);
    }
}
