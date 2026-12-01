<?php

namespace Tests\Feature\Admin;

use App\Filament\Actions\RemarkActions;
use Tests\TestCase;

/** Owner, 1 Dec: speak a remark instead of typing it. */
class VoiceInputTest extends TestCase
{
    public function test_the_mic_listens_in_bangla_and_writes_into_the_marked_box(): void
    {
        $html = view('filament.forms.voice-input')->render();

        $this->assertStringContainsString("rec.lang = 'bn-BD'", $html);
        $this->assertStringContainsString('[data-voice-target]', $html);
        $this->assertStringContainsString('বলে লিখুন', $html);
    }

    public function test_remark_box_is_the_mics_target(): void
    {
        $source = file_get_contents(app_path('Filament/Actions/RemarkActions.php'));

        $this->assertStringContainsString("VoiceInput::target(Textarea::make('body')", $source);
        $this->assertStringContainsString('VoiceInput::button()', $source);
        $this->assertTrue(class_exists(RemarkActions::class));
    }
}
