<?php

namespace App\Filament\Resources\Meetings\Pages;

use App\Enums\MeetingStatus;
use App\Filament\Resources\Meetings\MeetingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListMeetings extends ListRecords
{
    protected static string $resource = MeetingResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('নতুন মিটিং')];
    }

    public function getTabs(): array
    {
        return [
            'coming' => Tab::make('আসন্ন')->modifyQueryUsing(fn (Builder $query) => $query->where('status', MeetingStatus::Planned->value)->reorder('starts_at')),
            'done' => Tab::make('হয়েছে')->modifyQueryUsing(fn (Builder $query) => $query->where('status', MeetingStatus::Done->value)),
            'all' => Tab::make('সব'),
        ];
    }
}
