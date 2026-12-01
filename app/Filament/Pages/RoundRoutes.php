<?php

namespace App\Filament\Pages;

use App\Filament\Support\FeatureGate;
use App\Models\RoundLeg;
use App\Services\Routing\OsrmTravel;
use App\Services\Routing\RoundLegs;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use UnitEnum;

/**
 * F134: watch the office-round planner — is the road router up, and how far
 * are planned times from real ones (straight line vs road)? Admins only.
 */
class RoundRoutes extends Page
{
    use FeatureGate;

    protected string $view = 'filament.pages.round-routes';

    protected static ?string $slug = 'round-routes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'রাউন্ডের পথের হিসাব';

    protected static ?string $title = 'অফিস রাউন্ডের পথ: আন্দাজ বনাম আসল';

    protected ?string $subheading = 'রাউন্ডে প্রতিটা বাসায় যেতে আসলে কত লাগল, আর আমাদের হিসাব কত বলেছিল। এখান থেকে বোঝা যায় পথের হিসাব কতটা ঠিক, আর কোথায় ঠিক করতে হবে।';

    protected function getViewData(): array
    {
        $router = config('dawat.rounds.router');
        $status = 'off';
        $ms = null;
        if ($router === 'osrm') {
            try {
                $t = microtime(true);
                $res = Http::timeout(2)->connectTimeout(1)->get(rtrim((string) config('dawat.rounds.osrm_url'), '/').'/table/v1/bike/90.4260,23.7850;90.4160,23.7810');
                $ms = (int) round((microtime(true) - $t) * 1000);
                $status = $res->successful() && $res->json('code') === 'Ok' ? 'up' : 'down';
            } catch (Throwable) {
                $status = 'down';
            }
            if ($status === 'up') {
                Cache::forget(OsrmTravel::DOWN_KEY);
            }
        }

        return [
            'router' => $router,
            'status' => $status,
            'ms' => $ms,
            'factor' => (float) config('dawat.rounds.time_factor', 1.0),
            'summary' => app(RoundLegs::class)->summary(),
            'legs' => RoundLeg::with(['kitchen:id,display_name', 'shahidar:id,name'])->latest('id')->limit(60)->get(),
        ];
    }
}
