<?php

namespace App\Filament\Resources\Offers\Pages;

use App\Filament\Resources\Offers\OfferResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOffers extends ManageRecords
{
    protected static string $resource = OfferResource::class;

    protected ?string $subheading = 'অফার বানান, তারপর "বক্স" তালিকায় বা গ্রাহকের পাতায় কোনো একটা বেলার বক্সে "অফার" চেপে দিন। গৃহিণী, রাইডার আর অপারেশন হেড আগের মতোই পুরো টাকার হিসাবে পাবেন; ছাড়টা দাওয়াতের খরচ, এখানে আলাদা গোনা হয়।';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->mutateDataUsing(fn (array $data) => $data + ['created_by' => auth()->id()]),
        ];
    }
}
