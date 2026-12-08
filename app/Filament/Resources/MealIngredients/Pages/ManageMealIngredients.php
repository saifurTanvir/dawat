<?php

namespace App\Filament\Resources\MealIngredients\Pages;

use App\Filament\Resources\MealIngredients\MealIngredientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMealIngredients extends ManageRecords
{
    protected static string $resource = MealIngredientResource::class;

    protected ?string $subheading = 'গৃহিণীর অ্যাপের "দাম হিসাব" আর অ্যাডমিনের "খাবারের দাম হিসাব" এই দাম ধরে হিসাব করে। দাম বদলালে সব খাবারের খরচ সাথে সাথে বদলায়।';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('জিনিস যোগ করুন')->mutateDataUsing(fn (array $data) => MealIngredientResource::withPaisa($data)),
        ];
    }
}
