<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Pages\PairingsPage;
use App\Support\AdminFeatures;
use Filament\Widgets\Widget;

/** F161: a small card — how many customer–cook pairs, how many customers still without a cook. */
class PairsCard extends Widget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.pairs';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class) && PairingsPage::canAccess();
    }

    protected function getViewData(): array
    {
        return [
            'c' => $this->data()->pairCounts($this->zone()),
            'pairsUrl' => PairingsPage::link('paired', $this->zone()),
            'unpairedUrl' => PairingsPage::link('unpaired', $this->zone()),
        ];
    }
}
