<?php

namespace App\Filament\Pages;

use App\Filament\Actions\QuickAddActions;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Widgets\CallList;
use App\Filament\Widgets\CallOnboardingPending;
use App\Filament\Widgets\Dashboard\AttentionNow;
use App\Filament\Widgets\Dashboard\PairsCard;
use App\Filament\Widgets\Dashboard\PeopleCards;
use App\Filament\Widgets\Dashboard\TodayBoard;
use App\Filament\Widgets\Dashboard\TrendChart;
use App\Filament\Widgets\Dashboard\ZoneTable;
use App\Filament\Widgets\FollowUps;
use App\Filament\Widgets\GuestMealRequests;
use App\Filament\Widgets\MealRequests;
use App\Filament\Widgets\PinReviews;
use App\Filament\Widgets\PriceProblems;
use App\Filament\Widgets\SmsProblems;
use App\Models\OpsHeartbeat;
use App\Services\Admin\DashboardData;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * F58: the dashboard opens with "add a customer / cook / shahidar".
 * F149 (owner, 5 Dec): it answers "how is today going" and "what needs us now",
 * for all of Dhaka or one zone; the QR, ads and older numbers moved to "হিসাবের রিপোর্ট".
 */
class Dashboard extends BaseDashboard
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use HasFiltersForm;
    use InAdminMenu;

    protected function getHeaderActions(): array
    {
        // F69: the quick-add buttons belong to "নতুন মানুষ যোগ".
        return auth()->user()?->canUseFeature('import') ? QuickAddActions::all() : [];
    }

    /** F78: admins see whether the reply loops are working, above the buttons. */
    public function getSubheading(): string|Htmlable|null
    {
        if (! auth()->user()?->isAdmin()) {
            return null;
        }

        return view('filament.pages.partials.ops-summary', ['channels' => OpsHeartbeat::summary()]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->columns(['default' => 2])->components([
            Select::make('zone')->label('জোন')->placeholder('সব জোন')
                ->options(DashboardData::zones())->native(false),
            Select::make('day')->label('দিন')->default('today')->selectablePlaceholder(false)
                ->options(['today' => 'আজ', 'yesterday' => 'গতকাল'])->native(false),
        ]);
    }

    /** F149: "act now" first, then the lists to work through, then the numbers. */
    public function getWidgets(): array
    {
        return [
            PriceProblems::class, // F225: always first
            AttentionNow::class,
            CallList::class,
            CallOnboardingPending::class,
            FollowUps::class,
            PinReviews::class,
            MealRequests::class,
            GuestMealRequests::class,
            SmsProblems::class,
            PeopleCards::class,
            PairsCard::class,
            TodayBoard::class,
            ZoneTable::class,
            TrendChart::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
