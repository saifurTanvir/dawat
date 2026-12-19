<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Widgets\BaddaAdsSummary;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\DawatStats;
use App\Filament\Widgets\FocusSplitWidget;
use App\Filament\Widgets\TodayPlates;
use App\Filament\Widgets\TopKitchens;
use App\Filament\Widgets\TopQrCodes;
use App\Support\AdminFeatures;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** F149: what used to fill the dashboard — posts and contacts, QR codes, the Badda ads, plates per cook. */
class StatsReports extends Page
{
    use InAdminMenu; // owner, 19 Dec: group, order, name from App\Support\AdminMenu

    protected string $view = 'filament.pages.stats-reports';

    protected static ?string $slug = 'stats';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'হিসাবের রিপোর্ট';

    protected static string|\UnitEnum|null $navigationGroup = 'হিসাব ও রিপোর্ট';

    protected static ?string $title = 'হিসাবের রিপোর্ট';

    protected static ?int $navigationSort = 1;

    protected ?string $subheading = 'পোস্ট ও যোগাযোগ, আজকের প্লেট, সেরা রান্নাঘর, QR কোড আর বাড্ডার অ্যাড।';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class) || collect([DawatStats::class, TodayPlates::class, TopKitchens::class, BaddaAdsSummary::class])
            ->contains(fn ($w) => AdminFeatures::allows($w));
    }

    protected function getHeaderWidgets(): array
    {
        return [
            DawatStats::class,
            BaddaAdsSummary::class,
            FocusSplitWidget::class,
            TodayPlates::class,
            DailyActivityChart::class,
            TopKitchens::class,
            TopQrCodes::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 2;
    }
}
