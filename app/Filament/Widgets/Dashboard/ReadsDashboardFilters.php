<?php

namespace App\Filament\Widgets\Dashboard;

use App\Services\Admin\DashboardData;
use App\Support\DhakaTime;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** F149: the dashboard's zone and day filters, as every dashboard widget reads them. */
trait ReadsDashboardFilters
{
    use InteractsWithPageFilters;

    protected function zone(): ?int
    {
        $z = $this->pageFilters['zone'] ?? null;

        return ($z === null || $z === '' || ! array_key_exists((int) $z, DashboardData::zones())) ? null : (int) $z;
    }

    protected function day(): string
    {
        return ($this->pageFilters['day'] ?? 'today') === 'yesterday'
            ? now(DhakaTime::TZ)->subDay()->toDateString()
            : now(DhakaTime::TZ)->toDateString();
    }

    protected function isToday(): bool
    {
        return $this->day() === now(DhakaTime::TZ)->toDateString();
    }

    protected function zoneName(): string
    {
        $z = $this->zone();

        return $z === null ? 'সব জোন' : DashboardData::zones()[$z];
    }

    protected function data(): DashboardData
    {
        return app(DashboardData::class);
    }
}
