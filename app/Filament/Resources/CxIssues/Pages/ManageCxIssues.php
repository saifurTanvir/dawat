<?php

namespace App\Filament\Resources\CxIssues\Pages;

use App\Filament\Resources\CxIssues\CxIssueResource;
use Filament\Resources\Pages\ManageRecords;

class ManageCxIssues extends ManageRecords
{
    protected static string $resource = CxIssueResource::class;

    protected ?string $subheading = 'গ্রাহক খাবেন না, গৃহিণী খাবার দেবেন না, খাবার পছন্দ হয়নি, অতিথির খাবার — ফোন করুন, রিমার্কস লিখুন, যা করার করুন, তারপর "ব্যবস্থা হয়েছে"। ৩০ মিনিট খোলা থাকলে অ্যাডমিন জানেন।';
}
