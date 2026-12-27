<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Enums\PlanStatus;
use App\Filament\Resources\Plans\PlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPlans extends ListRecords
{
    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('নতুন পরিকল্পনা')];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('চলছে')->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', [PlanStatus::Draft->value, PlanStatus::Active->value])),
            'done' => Tab::make('শেষ')->modifyQueryUsing(fn (Builder $query) => $query->where('status', PlanStatus::Done->value)),
            'all' => Tab::make('সব'),
        ];
    }
}
