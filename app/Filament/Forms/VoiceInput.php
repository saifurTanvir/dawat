<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;

/**
 * Speak instead of typing (owner, 1 Dec): a mic button under a textarea that
 * writes what is said, in Bangla, into it. Uses the browser's own speech
 * recognition (Chrome on Android), so nothing is recorded or stored by us.
 */
final class VoiceInput
{
    /** Mark the textarea the mic writes into. */
    public static function target(Textarea $textarea): Textarea
    {
        return $textarea->extraInputAttributes(['data-voice-target' => '1']);
    }

    /** The mic button; put it right after the textarea in the same form. */
    public static function button(string $name = 'voice'): ViewField
    {
        return ViewField::make($name)
            ->hiddenLabel()
            ->dehydrated(false)
            ->view('filament.forms.voice-input');
    }
}
