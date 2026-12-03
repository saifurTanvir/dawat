<?php

namespace App\Filament\Resources\PriceGuides\Pages;

use App\Filament\Resources\PriceGuides\PriceGuideResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePriceGuides extends ManageRecords
{
    protected static string $resource = PriceGuideResource::class;

    protected ?string $subheading = 'গৃহিণীরা অ্যাপের হোম পেজে "কোন খাবারের সম্ভাব্য দাম কত রাখবেন" চাপলে এই তালিকা দেখেন। এখানে বদলালে সবার কাছে সাথে সাথে বদলে যায়, বটও নতুন তালিকা জানে।';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('খাবার যোগ করুন')->mutateDataUsing(fn (array $data) => PriceGuideResource::withPaisa($data)),
        ];
    }
}
