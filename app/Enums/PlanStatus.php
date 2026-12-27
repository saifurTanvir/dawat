<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** F247: where a plan stands. */
enum PlanStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Active = 'active';
    case Done = 'done';
    case Dropped = 'dropped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'খসড়া',
            self::Active => 'চলছে',
            self::Done => 'শেষ',
            self::Dropped => 'বাদ',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Active => 'info',
            self::Done => 'success',
            self::Dropped => 'danger',
        };
    }
}
