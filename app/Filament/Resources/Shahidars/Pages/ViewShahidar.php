<?php

namespace App\Filament\Resources\Shahidars\Pages;

use App\Filament\Actions\CloneActions;
use App\Filament\Actions\LoginHelpActions;
use App\Filament\Actions\RemarkActions;
use App\Filament\Actions\RemovalActions;
use App\Filament\Actions\ViewAsAction;
use App\Filament\Resources\Shahidars\ShahidarResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/** F49: a shahidar's history. */
class ViewShahidar extends ViewRecord
{
    protected static string $resource = ShahidarResource::class;

    public function getTitle(): string
    {
        return 'এলাকা ম্যানেজার: '.($this->getRecord()->name ?: $this->getRecord()->phone);
    }

    protected function getHeaderActions(): array
    {
        return [ViewAsAction::make(fn ($record) => $record, 'এলাকা ম্যানেজারের অ্যাপ দেখুন', 'shahidar'), LoginHelpActions::group(fn ($record) => $record), RemarkActions::add(fn ($record) => $record), EditAction::make(), CloneActions::shahidar(), RemovalActions::removeShahidar()];
    }
}
