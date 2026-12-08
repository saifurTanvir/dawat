<?php

namespace App\Filament\Resources\MealDishes\Pages;

use App\Filament\Resources\MealDishes\MealDishResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMealDishes extends ManageRecords
{
    protected static string $resource = MealDishResource::class;

    protected ?string $subheading = 'গৃহিণী "দাম হিসাব"-এ যা যা বাছতে পারেন। প্রতিটার খরচ = মূল জিনিস (কতটুকু, কাটার পর কত % থাকে) + তেল + মসলা-পেঁয়াজ ইত্যাদি।';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('খাবার যোগ করুন')->mutateDataUsing(fn (array $data) => MealDishResource::withPaisa($data)),
        ];
    }
}
