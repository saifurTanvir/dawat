<?php

namespace App\Filament\Widgets\Dashboard;

use App\Support\AdminFeatures;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

/** F149: the last 7 or 30 days — boxes delivered, new customers, cancelled, and Dawat's income. */
class TrendChart extends ChartWidget
{
    use ReadsDashboardFilters;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'কেমন চলছে';

    public ?string $filter = '7';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public function getDescription(): string|Htmlable|null
    {
        return $this->zoneName().' — ডেলিভারি হওয়া বক্স, নতুন গ্রাহক, বাতিল (বাঁ দিকে সংখ্যা), দাওয়াতের আয় (ডান দিকে ৳)';
    }

    protected function getFilters(): ?array
    {
        return ['7' => 'গত ৭ দিন', '30' => 'গত ৩০ দিন'];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $t = $this->data()->trend($this->zone(), $this->filter === '30' ? 30 : 7);

        return [
            'labels' => $t['labels'],
            'datasets' => [
                ['label' => 'ডেলিভারি', 'data' => $t['delivered'], 'borderColor' => '#1e5b3f', 'backgroundColor' => '#1e5b3f', 'tension' => .3, 'yAxisID' => 'y'],
                ['label' => 'নতুন গ্রাহক', 'data' => $t['customers'], 'borderColor' => '#2563eb', 'backgroundColor' => '#2563eb', 'tension' => .3, 'yAxisID' => 'y'],
                ['label' => 'বাতিল', 'data' => $t['cancelled'], 'borderColor' => '#dc2626', 'backgroundColor' => '#dc2626', 'tension' => .3, 'yAxisID' => 'y'],
                ['label' => 'আয় (৳)', 'data' => $t['revenue'], 'borderColor' => '#d97706', 'backgroundColor' => '#d97706', 'borderDash' => [6, 4], 'tension' => .3, 'yAxisID' => 'y1'],
            ],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'y' => ['beginAtZero' => true, 'position' => 'left', 'ticks' => ['precision' => 0]],
                'y1' => ['beginAtZero' => true, 'position' => 'right', 'grid' => ['drawOnChartArea' => false]],
            ],
        ];
    }
}
