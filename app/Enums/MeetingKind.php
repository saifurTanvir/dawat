<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** F246: what sort of meeting. */
enum MeetingKind: string implements HasLabel
{
    case Team = 'team';
    case Weekly = 'weekly';
    case Cooks = 'cooks';
    case Client = 'client';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Team => 'টিম মিটিং',
            self::Weekly => 'সাপ্তাহিক',
            self::Cooks => 'গৃহিণীদের সঙ্গে',
            self::Client => 'অফিস ক্লায়েন্ট',
            self::Other => 'অন্য',
        };
    }
}
