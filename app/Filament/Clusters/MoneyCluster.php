<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * F222 (owner, 19 Dec): all of Dawat's money on one page — tabs for the control board, the
 * running account, the cash box, the reconciliation, bills and the history of every change.
 */
class MoneyCluster extends Cluster
{
    protected static ?string $slug = 'taka';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $navigationLabel = 'টাকা';

    protected static ?string $clusterBreadcrumb = 'টাকা';

    protected static ?int $navigationSort = 3;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
}
