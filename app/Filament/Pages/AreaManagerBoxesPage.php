<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\User;
use App\Services\Shahidars\BoxRounds;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Owner, 3 Dec: one-time boxes per area manager — how many Dawat gave him,
 * how many he used (every plate picked up uses one), month by month, and how
 * many are left. New boxes are entered here.
 */
class AreaManagerBoxesPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.area-manager-boxes';

    protected static ?string $slug = 'area-manager-boxes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'বক্সের হিসাব';

    protected static ?string $title = 'এলাকা ম্যানেজারের বক্সের হিসাব';

    protected static ?int $navigationSort = 55;

    public function giveBoxesAction(): Action
    {
        return Action::make('giveBoxes')
            ->label('বক্স দিয়েছি')
            ->color('primary')
            ->modalDescription('এই এলাকা ম্যানেজারকে নতুন কতটা বক্স দিলেন।')
            ->schema([
                TextInput::make('boxes')->label('কতটা বক্স')->numeric()->required()->minValue(1)->maxValue(100000),
                TextInput::make('note')->label('নোট (ইচ্ছা হলে)')->maxLength(200),
            ])
            ->action(function (array $arguments, array $data) {
                BoxRounds::giveToAreaManager(User::findOrFail($arguments['shahidar']), auth()->user(), (int) $data['boxes'], $data['note'] ?? null);
                Notification::make()->title('বক্স দেওয়া লেখা হয়েছে')->success()->send();
            });
    }

    protected function getViewData(): array
    {
        return ['rows' => BoxRounds::ledger()];
    }
}
