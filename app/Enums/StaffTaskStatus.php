<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Owner (24 Dec): where one of the team's tasks stands. */
enum StaffTaskStatus: string implements HasColor, HasLabel
{
    case Todo = 'todo';
    case Doing = 'doing';
    case Done = 'done';
    case Dropped = 'dropped';

    public function label(): string
    {
        return match ($this) {
            self::Todo => 'শুরু হয়নি',
            self::Doing => 'চলছে',
            self::Done => 'শেষ',
            self::Dropped => 'বাদ',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Todo => 'gray',
            self::Doing => 'warning',
            self::Done => 'success',
            self::Dropped => 'gray',
        };
    }

    /** Not finished: goes on to the next day. */
    public function isOpen(): bool
    {
        return $this === self::Todo || $this === self::Doing;
    }
}
