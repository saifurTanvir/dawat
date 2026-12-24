<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Support\Roles;
use App\Support\StoreReview;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F237 (owner, 24 Dec): the login Google Play / App Store reviewers use. Admins only.
 */
class StoreReviewPage extends Page
{
    use InAdminMenu;

    protected string $view = 'filament.pages.store-review';

    protected static ?string $slug = 'store-review';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'স্টোর রিভিউ লগইন';

    protected static ?string $title = 'স্টোর রিভিউ লগইন';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole(Roles::ADMIN);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')
                ->label('বদলান')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->modalDescription('এই নম্বরে SMS যাবে না; নিচের কোড দিলেই লগইন হবে। প্লে স্টোরের "App access" ঘরে এই নম্বর আর কোড লিখবেন। টিমের কারও নম্বর দেওয়া যাবে না।')
                ->fillForm(fn () => ['on' => StoreReview::settings()['on'], 'phone' => StoreReview::settings()['phone']])
                ->schema([
                    Toggle::make('on')->label('চালু'),
                    TextInput::make('phone')->label('রিভিউয়ের নম্বর')->tel()->placeholder('01XXXXXXXXX'),
                    TextInput::make('code')->label('কোড (৬ অঙ্ক)')->password()->revealable()->regex('/^\d{6}$/')
                        ->helperText('আগের কোড রাখতে খালি রাখুন। কোডটা চ্যাটে কাউকে পাঠাবেন না — শুধু প্লে স্টোরের ঘরে লিখবেন।'),
                ])
                ->action(function (array $data) {
                    $error = StoreReview::save((bool) $data['on'], $data['phone'] ?? null, $data['code'] ?? null, auth()->user());
                    if ($error) {
                        Notification::make()->title('রাখা গেল না')->body($error)->danger()->send();
                        throw ValidationException::withMessages(['phone' => $error]);
                    }
                    Notification::make()->title('রাখা হয়েছে')->success()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $s = StoreReview::settings();

        return ['on' => (bool) $s['on'], 'phone' => $s['phone'], 'hasCode' => (bool) $s['code_hash']];
    }
}
