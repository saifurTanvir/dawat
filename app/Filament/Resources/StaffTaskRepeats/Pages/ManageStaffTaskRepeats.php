<?php

namespace App\Filament\Resources\StaffTaskRepeats\Pages;

use App\Filament\Pages\StaffTasksPage;
use App\Filament\Resources\StaffTaskRepeats\StaffTaskRepeatResource;
use App\Services\Staff\StaffTasks;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageStaffTaskRepeats extends ManageRecords
{
    protected static string $resource = StaffTaskRepeatResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('নতুন নিয়মিত কাজ')
                ->mutateDataUsing(fn (array $data) => StaffTaskRepeatResource::clean($data) + ['created_by' => auth()->id()])
                ->after(fn () => StaffTasks::runRepeats()), // a time already passed today comes now
            Action::make('back')->label('টিমের কাজ')->color('gray')->url(StaffTasksPage::getUrl()),
        ];
    }
}
