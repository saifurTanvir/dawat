<?php

namespace App\Filament\Widgets\Dashboard;

use App\Support\AdminFeatures;
use Filament\Widgets\Widget;

/** F149/F150: who we have — cooks, regular customers, area managers, zones and free plates; every number opens its list. */
class PeopleCards extends Widget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.people';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    protected function getViewData(): array
    {
        return [
            'zoneName' => $this->zoneName(),
            'zone' => $this->zone(),
            'day' => $this->isToday() ? null : 'yesterday',
            'p' => $this->data()->people($this->zone(), $this->day()),
            'cap' => $this->data()->capacity($this->zone()),
        ];
    }
}
