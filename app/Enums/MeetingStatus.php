<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** F246: where a meeting stands. */
enum MeetingStatus: string implements HasColor, HasLabel
{
    case Planned = 'planned';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Planned => 'আসন্ন',
            self::Done => 'হয়েছে',
            self::Cancelled => 'বাতিল',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planned => 'info',
            self::Done => 'success',
            self::Cancelled => 'gray',
        };
    }
}
