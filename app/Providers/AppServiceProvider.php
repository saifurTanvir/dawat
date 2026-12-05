<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Ai\AnthropicFoodAssistant;
use App\Services\Ai\FoodAssistant;
use App\Services\Ai\NullFoodAssistant;
use App\Services\Otp\BulkSmsBdSender;
use App\Services\Otp\LoggingOtpSender;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\OtpSender;
use App\Services\Routing\OsrmTravel;
use App\Services\Routing\StraightLineTravel;
use App\Services\Routing\TravelTimes;
use App\Services\ShareCards\BrowsershotRenderer;
use App\Services\ShareCards\ShareCardRenderer;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ShareCardRenderer::class, BrowsershotRenderer::class);

        // F132/F134: travel times for office rounds — our own road router (OSRM); straight lines when it is off or down.
        $this->app->bind(TravelTimes::class, fn ($app) => config('dawat.rounds.router') === 'osrm'
            ? $app->make(OsrmTravel::class)
            : $app->make(StraightLineTravel::class));

        $this->app->bind(FoodAssistant::class, fn () => match (config('services.ai.driver')) {
            'anthropic' => new AnthropicFoodAssistant,
            default => new NullFoodAssistant,
        });

        $this->app->bind(OtpSender::class, function () {
            // F50: every send is logged; refusals alert the admins.
            return new LoggingOtpSender(match (config('services.otp.driver')) {
                'log' => new LogOtpSender,
                'bulksmsbd' => new BulkSmsBdSender,
                default => throw new InvalidArgumentException('Unknown OTP_DRIVER: '.config('services.otp.driver')),
            });
        });
    }

    public function boot(): void
    {
        // F143: on a phone, tapping a select inside the filter dropdown closed the
        // dropdown, so area and zone could not be chosen. Filters open in a modal.
        Table::configureUsing(fn (Table $table) => $table->filtersLayout(FiltersLayout::Modal));

        if (config('services.otp.any_code') && ! $this->app->environment('local', 'staging')) {
            // Has no effect in production, but someone left it on: say so.
            logger()->warning('OTP_ANY_CODE is set but ignored because APP_ENV is not "local" or "staging". Remove it from this .env.');
        }

        // Read from config (not env) so it still works after `php artisan optimize`.
        if ($proxies = config('dawat.trusted_proxies')) {
            TrustProxies::at($proxies === ['*'] ? '*' : $proxies);
        }

        // Store UTC, show Dhaka time in the admin panel.
        FilamentTimezone::set(config('app.display_timezone'));

        // Per-IP cap on OTP endpoints, on top of the per-phone limits in OtpService.
        // Staging (owner, 3 Dec): no per-IP cap, so testers are never locked out; and the message is Bangla.
        RateLimiter::for('otp', fn (Request $request) => app()->environment('staging') ? Limit::none() : array_map(
            fn (Limit $limit) => $limit->response(fn () => response()->json([
                'message' => 'অনেকবার চেষ্টা করা হয়েছে। কিছুক্ষণ পরে আবার চেষ্টা করুন।',
            ], 429)),
            [
                Limit::perMinute(10)->by($request->ip()),
                Limit::perDay(config('dawat.otp.per_ip_per_day'))->by('day:'.$request->ip()),
            ],
        ));
        // Only sending a code costs money, so the app-wide cap applies to that route alone.
        RateLimiter::for('otp-send', fn () => Limit::perHour(config('dawat.otp.global_per_hour'))->by('otp-global')
            ->response(fn () => response()->json([
                'message' => 'এখন অনেকে একসাথে কোড চাইছেন। কয়েক মিনিট পরে আবার চেষ্টা করুন।',
            ], 429)));
        // F53: the public shahidar form.
        RateLimiter::for('apply', fn (Request $request) => [Limit::perMinute(3)->by($request->ip()), Limit::perDay(10)->by('day:'.$request->ip())]);
        RateLimiter::for('feed', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        // AI calls cost money: per cook per day.
        RateLimiter::for('ai', fn (Request $request) => Limit::perDay(40)->by('ai:'.$request->user()?->id));
        RateLimiter::for('comments', fn (Request $request) => Limit::perMinute(5)->by($request->user()?->id ?: $request->ip()));
        // Stops anyone harvesting cooks' numbers by tapping every post.
        RateLimiter::for('contact', fn (Request $request) => array_filter([
            Limit::perMinute(10)->by($request->ip()),
            Limit::perDay(60)->by($request->ip()),
            ($id = auth('sanctum')->id()) ? Limit::perDay(30)->by('user:'.$id) : null,
        ]));

        // F3: only approved cooks who finished kitchen setup may publish food.
        // F27: shahidar pages and actions
        Gate::define('work-as-shahidar', fn (User $user): bool => $user->isShahidar() && ! $user->isBlocked());

        Gate::define('publish-posts', function (User $user): bool {
            $kitchen = $user->kitchen;

            return $user->isCook() && ! $user->isBlocked()
                && $kitchen !== null && $kitchen->isApproved() && $kitchen->isSetUp();
        });
    }
}
