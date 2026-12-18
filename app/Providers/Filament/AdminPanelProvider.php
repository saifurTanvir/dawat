<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\EnglishSearch;
use App\Filament\Support\LetterAvatars;
use App\Http\Controllers\Admin\QrCodeController;
use App\Http\Controllers\Admin\StickerSheetController;
use App\Http\Middleware\LogAdminPages;
use Filament\Forms\Components\Select;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /** Field and filter names that pick an area or a zone. */
    public const AREA_PICKERS = ['area', 'area_id', 'area_ids', 'zone', 'reachAreas', 'reach_area_ids'];

    public function boot(): void
    {
        // F137: every area / zone dropdown in the admin can be filtered by typing a few letters.
        Select::configureUsing(fn (Select $select) => in_array($select->getName(), self::AREA_PICKERS, true) ? $select->searchable() : null);
        SelectFilter::configureUsing(fn (SelectFilter $filter) => in_array($filter->getName(), self::AREA_PICKERS, true) ? $filter->searchable() : null);

        // F152: Bangla names are found by typing them in English letters too ("badda" → "বাড্ডা"):
        // in every dropdown (fields with a relationship add EnglishSearch::selectResults
        // themselves, after ->relationship()), every filter, every table search box and the
        // top search bar (SearchesByEnglishLetters on the resources).
        Select::configureUsing(fn (Select $select) => $select->getSearchResultsUsing(EnglishSearch::selectResults(...)));
        SelectFilter::configureUsing(fn (SelectFilter $filter) => $filter->getSearchResultsUsing(EnglishSearch::selectResults(...)));
        Table::configureUsing(fn (Table $table) => $table->searchUsing(fn (Builder $query, string $search, $livewire) => EnglishSearch::searchTable($query, $search, $livewire->getTable())));
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // F58: microphone buttons for Bangla voice typing in the quick-add forms.
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.voice-input'))
            // F71: "you are seeing the panel as a staff member — back to admin"
            ->renderHook(PanelsRenderHook::BODY_START, fn () => view('filament.staff-view-bar'))
            // F62: map + address search for the home-location box.
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.location-assets'))
            ->login(Login::class)
            ->brandName('দাওয়াত অ্যাডমিন')
            ->brandLogo(asset('brand/wordmark.png'))
            ->brandLogoHeight('2.25rem')
            ->favicon(asset('icons/favicon-48.png'))
            ->colors([
                'primary' => Color::hex('#1e5b3f'),
                'warning' => Color::hex('#e8a90c'),
                'danger' => Color::hex('#b8322a'),
            ])
            ->font('Noto Sans Bengali')
            ->defaultAvatarProvider(LetterAvatars::class)
            // Owner, 7 Dec: the five most used — customers, cooks, offices, area managers,
            // zones — first, in their own group; the rest below.
            ->navigationGroups([
                NavigationGroup::make('প্রধান')->collapsible(false),
                ...array_map(fn (string $g) => NavigationGroup::make($g), ['রাঁধুনি ও খাবার', 'নিয়মিত খাবার', 'হিসাব ও রিপোর্ট', 'নিরাপত্তা', 'সেটিংস']),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters') // F222: টাকা
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // F23 widgets are discovered from app/Filament/Widgets.
            ->widgets([])
            ->authenticatedRoutes(function () {
                Route::get('qr/{qr}/poster', [QrCodeController::class, 'poster'])->name('qr.poster');
                Route::get('qr/{qr}/png', [QrCodeController::class, 'png'])->name('qr.png');
                Route::get('stickers/sheet/{batch}', StickerSheetController::class)->name('stickers.sheet');
            })
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                LogAdminPages::class, // F201
            ]);
    }
}
