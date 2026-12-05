<?php

namespace App\Filament\Widgets\Dashboard;

use App\Support\AdminFeatures;
use Filament\Widgets\Widget;

/** F149: "এখনই দেখুন" — only what needs someone to act today; empty when all is well. */
class AttentionNow extends Widget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.attention';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    protected function getViewData(): array
    {
        return ['items' => $this->data()->attention($this->zone())];
    }
}
