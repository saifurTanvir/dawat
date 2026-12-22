<?php

namespace App\Filament\Concerns;

use App\Support\AdminMenu;
use UnitEnum;

/** Owner (19 Dec): a menu's group, order and name come from App\Support\AdminMenu. */
trait InAdminMenu
{
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        // A tab inside a cluster (App\Filament\Clusters) has no group of its own.
        if (method_exists(static::class, 'getCluster') && filled(static::getCluster())) {
            return null;
        }

        return AdminMenu::group(static::class) ?? parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return AdminMenu::sort(static::class) ?? parent::getNavigationSort();
    }

    public static function getNavigationLabel(): string
    {
        return AdminMenu::label(static::class) ?? parent::getNavigationLabel();
    }
}
