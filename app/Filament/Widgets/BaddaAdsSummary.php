<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\BaddaAdsReport;
use App\Models\Order;
use App\Services\Ads\BaddaAds;
use App\Support\AdminFeatures;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** F93: one line per Badda ad on top of the dashboard; the page has the details. */
class BaddaAdsSummary extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return AdminFeatures::allows(BaddaAdsReport::class);
    }

    protected static ?int $sort = -1;

    // The report reads every lead since launch: draw the page first, refresh every two minutes (Filament's default is 5s).
    protected static bool $isLazy = true;

    protected ?string $pollingInterval = '120s';

    protected ?string $heading = 'বাড্ডা অ্যাড — আজকের হিসাব';

    protected function getStats(): array
    {
        $bn = fn ($n) => Order::banglaDigits((string) $n);

        return collect(app(BaddaAds::class)->daily())->map(function (array $both) use ($bn) {
            [$t, $a] = [$both['today'], $both['total']];
            $result = $t['results'][1] ?? $t['results'][0];

            return Stat::make($a['label'].' অ্যাড', 'আজ '.$bn($t['total']).' জন · মোট '.$bn($a['total']))
                ->description('আজ: উত্তর '.$bn($t['answered']).' · Messenger '.$bn($t['messenger']).' · WhatsApp '.$bn($t['whatsapp']).' · কমেন্ট '.$bn($t['comments']).' · '.$result[0].' '.$bn($result[1]))
                ->color($t['answered'] < $t['total'] ? 'warning' : 'success')
                ->url(BaddaAdsReport::getUrl());
        })->values()->all();
    }
}
