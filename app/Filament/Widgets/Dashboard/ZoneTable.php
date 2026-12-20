<?php

namespace App\Filament\Widgets\Dashboard;

use App\Models\User;
use App\Support\AdminFeatures;
use App\Support\Roles;
use Filament\Widgets\Widget;

/** F149: zone by zone — people, the day's boxes, tomorrow and plates; tap a zone for its areas. */
class ZoneTable extends Widget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.zones';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    protected function getViewData(): array
    {
        $zones = $this->data()->zoneTable($this->day());
        if ($this->zone() !== null) {
            $zones = array_values(array_filter($zones, fn ($z) => $z['key'] === $this->zone()));
        }

        return ['allAreas' => User::role(Roles::SHAHIDAR)->where('all_areas', true)->orderBy('name')->pluck('name'), // owner, 20 Dec
            'day' => $this->isToday() ? null : 'yesterday', 'zones' => $zones, 'isToday' => $this->isToday(), 'open' => $this->zone() !== null];
    }
}
