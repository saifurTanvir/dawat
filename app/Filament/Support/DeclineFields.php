<?php

namespace App\Filament\Support;

use App\Services\Orders\BookingPlanner;
use App\Services\Regular\Declines;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/** Owner (21 Dec): why they said no, and when to reach them again — for customers and leads alike. */
final class DeclineFields
{
    /** @return array<int, mixed> */
    public static function make(?string $reason = null): array
    {
        return [
            Select::make('decline_reason')->label('কেন')->options(Declines::REASONS)->required()->native(false)->live()
                ->default($reason)
                ->afterStateUpdated(fn ($state, Set $set) => $set('when', Declines::defaultWhen($state))),
            Textarea::make('decline_note')->label('নোট (ইচ্ছা হলে)')->rows(2)->maxLength(300),
            Radio::make('when')->label('আবার কবে যোগাযোগ')->options(Declines::WHEN)->inline()->required()->live()
                ->default(Declines::defaultWhen($reason)),
            DatePicker::make('when_date')->label('তারিখ')->native(false)->minDate(BookingPlanner::today())
                ->required(fn (Get $get) => $get('when') === 'date')->visible(fn (Get $get) => $get('when') === 'date'),
        ];
    }

    public static function followUpOn(array $data): ?string
    {
        return Declines::followUpOn((string) ($data['when'] ?? '3'), $data['when_date'] ?? null);
    }
}
