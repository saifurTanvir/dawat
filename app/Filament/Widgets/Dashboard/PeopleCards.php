<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Pages\ZoneMap;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Resources\Shahidars\ShahidarResource;
use App\Models\Order;
use App\Support\AdminFeatures;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** F149: who we have — cooks, regular customers, area managers, zones and free plates. */
class PeopleCards extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    protected function getHeading(): ?string
    {
        return 'মানুষ — '.$this->zoneName();
    }

    protected function getStats(): array
    {
        $bn = fn ($n) => Order::banglaDigits((string) $n);
        $p = $this->data()->people($this->zone(), $this->day());
        $cap = $this->data()->capacity($this->zone());
        $url = fn (string $resource, string $status) => rescue(fn () => $resource::getUrl('index', ['filters' => ['status' => ['value' => $status]]]), null, false);

        $stats = [
            Stat::make('গৃহিণী', $bn($p['cooks']))
                ->description('অনুমোদনের অপেক্ষায় '.$bn($p['cooks_pending']).' · এ সপ্তাহে নতুন '.$bn($p['cooks_new']))
                ->color($p['cooks_pending'] > 0 ? 'warning' : 'success')
                ->url($url(KitchenResource::class, 'approved')),
            Stat::make('নিয়মিত গ্রাহক', $bn($p['customers']))
                ->description('আজ বিরতিতে '.$bn($p['customers_paused']).' · গৃহিণী খোঁজা বাকি '.$bn($p['customers_waiting']).' · এ সপ্তাহে নতুন '.$bn($p['customers_new']))
                ->color('primary')
                ->url($url(CustomerResource::class, 'active')),
            Stat::make('এলাকা ম্যানেজার', $bn($p['managers']))
                ->description('আজ বক্স নিয়ে কাজ করছেন '.$bn($p['managers_today']).' জন')
                ->color('info')
                ->url(rescue(fn () => ShahidarResource::getUrl('index'), null, false)),
        ];
        foreach ($cap as $c) {
            $stats[] = Stat::make($c['label'].' — আরও নেওয়া যাবে', $bn($c['free']).' প্লেট')
                ->description('গৃহিণীরা দেন '.$bn($c['capacity']).' · নিয়মিত গ্রাহকের জন্য ধরা '.$bn($c['booked']))
                ->color($c['free'] === 0 ? 'danger' : ($c['free'] < 5 ? 'warning' : 'success'));
        }
        if ($this->zone() === null) {
            $stats[] = Stat::make('চালু জোন', $bn($p['zones_live']))
                ->description('যেখানে গৃহিণী বা গ্রাহক আছেন')
                ->color('gray')
                ->url(rescue(fn () => ZoneMap::getUrl(), null, false));
        }

        return $stats;
    }
}
