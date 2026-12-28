<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Filament\Resources\Plans\PlanResource;
use App\Services\Staff\StaffTasks;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [...PlanResource::planActions(), ViewAction::make(), DeleteAction::make()];
    }

    /** F250: a repeating step whose time has already come today comes now. */
    protected function afterSave(): void
    {
        StaffTasks::runRepeats();
    }
}
