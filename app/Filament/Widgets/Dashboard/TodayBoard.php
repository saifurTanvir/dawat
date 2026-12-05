<?php

namespace App\Filament\Widgets\Dashboard;

use App\Support\AdminFeatures;
use Filament\Widgets\Widget;

/** F149: the day's boxes meal by meal, menus sent, money, and tomorrow — refreshed every minute. */
class TodayBoard extends Widget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.today';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    protected function getViewData(): array
    {
        $d = $this->data();
        $today = $this->isToday();

        return [
            'isToday' => $today,
            'zone' => $this->zone(),
            'day' => $today ? null : 'yesterday',
            'zoneName' => $this->zoneName(),
            'funnel' => $d->funnel($this->zone(), $this->day()),
            'menus' => $today ? $d->menus($this->zone()) : null,
            'money' => auth()->user()?->canUseFeature('money') || auth()->user()?->isAdmin() ? $d->money($this->zone(), $this->day()) : null,
            'tomorrow' => $today ? $d->tomorrow($this->zone()) : null,
        ];
    }
}
