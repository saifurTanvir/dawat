<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Services\Ads\BaddaAds;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;

/** F93/F127: the Badda ads, side by side (customers first), today on top and since launch below — counted fresh every time the page opens. */
class BaddaAdsReport extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.badda-ads-report';

    protected static ?string $slug = 'badda-ads';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?string $navigationLabel = 'বাড্ডা অ্যাডের রিপোর্ট';

    protected static string|\UnitEnum|null $navigationGroup = 'হিসাব ও রিপোর্ট';

    protected static ?string $title = 'বাড্ডা অ্যাডের রিপোর্ট';

    protected static ?int $navigationSort = 2;

    protected ?string $subheading = 'বাড্ডার অ্যাডগুলো — গ্রাহকের অ্যাড আগে: কে কোন পথে এলেন (Messenger, WhatsApp, কমেন্ট), আমরা উত্তর দিয়েছি কিনা, আর কতজন যোগ হলেন। প্রতিটায় ওপরে আজকের হিসাব, নিচে মোট। পাতা খুললেই নতুন হিসাব।';

    protected function getViewData(): array
    {
        return [
            'ads' => app(BaddaAds::class)->daily(),
            'commentsError' => Cache::get('ads:comments-error'),
            'commentsSynced' => Cache::get('ads:comments-synced'),
        ];
    }
}
