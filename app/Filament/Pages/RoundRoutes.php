<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\Order;
use App\Models\RoundLeg;
use App\Services\Routing\OsrmTravel;
use App\Services\Routing\RoundLegs;
use App\Services\Routing\TimeFactor;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use UnitEnum;

/**
 * F134: watch the office-round planner — is the road router up, and how far
 * are planned times from real ones (straight line vs road)? Admins, and staff whose role has "অর্ডার ও ডেলিভারি" (F178).
 */
class RoundRoutes extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.round-routes';

    protected static ?string $slug = 'round-routes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'রাউন্ডের পথের হিসাব';

    protected static ?string $title = 'অফিস রাউন্ডের পথ: আন্দাজ বনাম আসল';

    protected ?string $subheading = 'রাউন্ডে প্রতিটা বাসায় যেতে আসলে কত লাগল, আর আমাদের হিসাব কত বলেছিল। এখান থেকে বোঝা যায় পথের হিসাব কতটা ঠিক, আর কোথায় ঠিক করতে হবে।';

    /** F162 (owner, 8 Dec): set the time factor here instead of in the server's .env. */
    protected function getHeaderActions(): array
    {
        $suggest = fn () => app(RoundLegs::class)->summary()['suggest'];
        $bn = fn ($n) => Order::banglaDigits((string) $n);

        return [
            Action::make('useSuggestion')
                ->label(fn () => 'প্রস্তাবিত গুণক বসান ('.$bn($suggest()).')')
                ->icon(Heroicon::OutlinedSparkles)->color('success')
                ->visible(fn () => ($s = $suggest()) !== null && abs($s - TimeFactor::get()) >= 0.05)
                ->requiresConfirmation()
                ->modalDescription(fn () => 'গত ৩০ দিনের আসল রাউন্ড দেখে প্রস্তাব '.$bn($suggest()).'। এখন আছে '.$bn(TimeFactor::get()).'। বসালে এখন থেকে রাউন্ডের আনুমানিক সময় আর গৃহিণীকে আগাম খবর এই হিসাবে হবে।')
                ->action(function () use ($suggest, $bn) {
                    $v = TimeFactor::set((float) $suggest(), auth()->user());
                    Notification::make()->title('সময়ের গুণক এখন '.$bn($v))->success()->send();
                }),
            Action::make('setFactor')
                ->label('গুণক বদলান')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                ->fillForm(fn () => ['factor' => TimeFactor::get()])
                ->schema([
                    TextInput::make('factor')->label('সময়ের গুণক')->numeric()->required()
                        ->minValue(TimeFactor::MIN)->maxValue(TimeFactor::MAX)->step(0.05)
                        ->helperText('রাউটারের সময় × এই গুণক = আনুমানিক সময়। ১ মানে ফাঁকা রাস্তা; ১.৫ মানে দেড় গুণ সময় ধরে। '.$bn(TimeFactor::MIN).' থেকে '.$bn(TimeFactor::MAX).'।'),
                ])
                ->action(function (array $data) use ($bn) {
                    $v = TimeFactor::set((float) $data['factor'], auth()->user());
                    Notification::make()->title('সময়ের গুণক এখন '.$bn($v))->success()->send();
                }),
        ];
    }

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
            'factor' => TimeFactor::get(),
            'factorSet' => TimeFactor::isSet(),
            'summary' => app(RoundLegs::class)->summary(),
            'legs' => RoundLeg::with(['kitchen:id,display_name', 'shahidar:id,name'])->latest('id')->limit(60)->get(),
        ];
    }
}
