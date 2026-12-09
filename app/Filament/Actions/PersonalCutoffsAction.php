<?php

namespace App\Filament\Actions;

use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Settings\Cutoffs;
use App\Support\ContactHours;
use App\Support\Roles;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * F177 (owner, 9 Dec): the admin sets times for one cook or one customer. A time left as
 * "সবার মতো" follows the "সময়সীমা" page; a set one is honoured instead. Admins only.
 */
final class PersonalCutoffsAction
{
    public static function make(): Action
    {
        return Action::make('personalCutoffs')
            ->label(fn (Kitchen|Customer $record) => $record->cutoffs ? 'নিজের সময়সীমা ('.Order::banglaDigits((string) count($record->cutoffs)).')' : 'নিজের সময়সীমা')
            ->icon(Heroicon::OutlinedClock)
            ->color(fn (Kitchen|Customer $record) => $record->cutoffs ? 'warning' : 'gray')
            ->visible(fn () => auth()->user()?->hasRole(Roles::ADMIN))
            ->modalHeading(fn (Kitchen|Customer $record) => ($record instanceof Kitchen ? 'এই গৃহিণীর' : 'এই গ্রাহকের').' নিজের সময়সীমা')
            ->modalDescription('ফাঁকা রাখলে সবার মতো ("সময়সীমা" পাতার সময়)। কোনোটা দিলে শুধু এঁর জন্য সেটাই চলবে।')
            ->fillForm(fn (Kitchen|Customer $record) => $record->cutoffs ?? [])
            ->schema(fn (Kitchen|Customer $record) => collect($record instanceof Kitchen ? Cutoffs::COOK_KEYS : Cutoffs::CUSTOMER_KEYS)
                ->map(fn (string $key) => in_array($key, Cutoffs::TIME_KEYS, true) ? self::time($key) : self::number($key))->all())
            ->modalSubmitActionLabel('রাখুন')
            ->action(function (Kitchen|Customer $record, array $data, Action $action) {
                $errors = Cutoffs::savePerson($record, $data);
                if ($errors !== []) {
                    Notification::make()->title('রাখা হয়নি')->body(implode(' ', $errors))->danger()->send();
                    $action->halt();

                    return;
                }
                Notification::make()->title($record->fresh()->cutoffs ? 'এঁর নিজের সময় রাখা হয়েছে' : 'এখন সবার মতো সময়')->success()->send();
            });
    }

    private static function everyone(string $key): string
    {
        $v = Cutoffs::all()[$key];

        return 'সবার মতো ('.(in_array($key, Cutoffs::TIME_KEYS, true) ? ContactHours::clock((string) $v) : Order::banglaDigits((string) $v)).')';
    }

    private static function time(string $key): Select
    {
        $options = [];
        for ($m = 0; $m < 24 * 60; $m += 15) {
            $hm = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            $options[$hm] = ContactHours::clock($hm);
        }
        $options['24:00'] = 'রাত ১২টা (মাঝরাত)';

        return Select::make($key)->label(Cutoffs::LABELS[$key])->options($options)->searchable()->placeholder(self::everyone($key));
    }

    private static function number(string $key): TextInput
    {
        return TextInput::make($key)->label(Cutoffs::LABELS[$key])->numeric()->integer()->placeholder(self::everyone($key));
    }
}
