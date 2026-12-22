<?php

namespace App\Filament\Clusters;

use App\Filament\Concerns\InAdminMenu;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;

/**
 * Owner (22 Dec): one "দাম" menu instead of four — the meal calculator, the market prices it uses,
 * the dishes and the cooks' price list, as tabs on one page.
 */
class Prices extends Cluster
{
    use InAdminMenu;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?string $navigationLabel = 'খাবারের দাম';

    protected static ?string $clusterBreadcrumb = 'খাবারের দাম';

    protected static ?string $slug = 'prices';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
}
