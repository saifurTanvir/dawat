<?php

use App\Filament\Resources\CallRecordings\CallRecordingResource;
use App\Http\Controllers\Web\AdLeadController;
use App\Http\Controllers\Web\AppDownloadController;
use App\Http\Controllers\Web\BillController;
use App\Http\Controllers\Web\BoxLabelController;
use App\Http\Controllers\Web\CallListController;
use App\Http\Controllers\Web\MessengerConnectController;
use App\Http\Controllers\Web\MoneyProofController;
use App\Http\Controllers\Web\OpsHeartbeatController;
use App\Http\Controllers\Web\PinController;
use App\Http\Controllers\Web\PinlessOutsideMessengerController;
use App\Http\Controllers\Web\PriceCalculatorController;
use App\Http\Controllers\Web\SeoController;
use App\Http\Controllers\Web\SpaController;
use App\Http\Controllers\Web\WebLeadController;
use App\Models\CallRecording;
use App\Services\Admin\StaffView;
use App\Services\Kitchens\PinlessCallList;
use App\Support\Geo\Geocoder;
use App\Support\QrImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
| The Vue PWA handles every path that is not the API, the admin panel or a
| framework route. Vue Router decides what to show.
*/

// F31: pages for search engines and people arriving from Google.
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('seo.robots');
Route::get('/area/{slug}', [SeoController::class, 'area'])->where('slug', '[a-z0-9-]+')->name('seo.area');
Route::get('/lunch', [SeoController::class, 'lunch'])->name('seo.lunch');
Route::get('/rannaghor', [SeoController::class, 'rannaghor'])->name('seo.rannaghor');
Route::get('/about', [SeoController::class, 'about'])->name('seo.about');

// F36: QR for the install page, to scan from another phone.
Route::get('/app/qr.svg', fn () => response(QrImage::svg(url('/app')), 200, [
    'Content-Type' => 'image/svg+xml',
    'Cache-Control' => 'public, max-age=86400',
]))->name('app.qr');

// F244: the Android app as an APK from our own site, until the Play Store has it.
Route::get('/app/android/{app}.json', [AppDownloadController::class, 'show'])->whereIn('app', AppDownloadController::APPS)->name('app.android.info');
Route::get('/app/android/{app}.apk', [AppDownloadController::class, 'download'])->whereIn('app', AppDownloadController::APPS)->name('app.android.apk');
Route::get('/app/android/{app}.aab', [AppDownloadController::class, 'bundle'])->whereIn('app', AppDownloadController::APPS)->name('app.android.aab');

// F50: the admin shows a one-time login link as a QR on their own screen.
Route::get('/admin-tools/login-qr', function (Request $request) {
    abort_unless($request->user()?->hasRole('admin'), 403);
    $url = (string) $request->query('u');
    abort_unless(str_starts_with($url, url('/l/')), 404);

    return response()->view('admin.login-qr', ['url' => $url, 'svg' => QrImage::svg($url)])->header('Cache-Control', 'no-store');
})->name('admin.login-qr');

// F71: back to the admin's own login after looking at the panel as a staff member.
Route::get('/admin-tools/staff-view/stop', fn () => StaffView::stop())->name('admin.staff-view.stop');

// F94: a zone's cooks without a pin, to call (admins only — carries each cook's own location link).
Route::get('/admin-tools/pinless-calls.csv', function (Request $request, PinlessCallList $list) {
    abort_unless($request->user()?->isAdmin(), 403);
    $rows = $list->rows($request->user());
    $csv = function () use ($rows) {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, PinlessCallList::HEADERS);
        foreach ($rows as $r) {
            fputcsv($out, $r);
        }
        fclose($out);
    };
    $name = 'dawat-badda-pin-baki-'.now(config('app.display_timezone'))->format('Y-m-d').'.csv';

    return $request->boolean('view')
        ? response()->stream($csv, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store'])
        : response()->streamDownload($csv, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
})->name('admin.pinless-calls');

// F62: admins look up a home pin from an address or a map link (the panel's location box). F69: staff too.
Route::get('/admin-tools/geocode', function (Request $request, Geocoder $geocoder) {
    abort_unless($request->user()?->isTeam(), 403);
    $q = (string) $request->validate(['q' => ['required', 'string', 'min:3', 'max:500']])['q'];

    return response()->json(['data' => $geocoder->search($q)]);
})->middleware('throttle:60,1')->name('admin.geocode');

// F78: the reply loops check in (admin's own browser); the status page shows it.
Route::post('/admin-tools/heartbeat', [OpsHeartbeatController::class, 'store'])
    ->middleware('throttle:120,1')->name('admin.heartbeat');
// F86: reconnect the Facebook page with Facebook Login (no token copying).
Route::get('/admin-tools/messenger/connect', [MessengerConnectController::class, 'start'])
    ->middleware('throttle:10,1')->name('admin.messenger.connect');
Route::get('/admin-tools/messenger/connect/callback', [MessengerConnectController::class, 'callback'])
    ->middleware('throttle:10,1')->name('admin.messenger.connect.callback');
// F87: work through the call list from the admin's browser.
Route::get('/admin-tools/call-list', [CallListController::class, 'index'])->middleware('throttle:30,1')->name('admin.call-list.json');
Route::post('/admin-tools/call-list/{callRequest}/note', [CallListController::class, 'note'])->middleware('throttle:120,1')->name('admin.call-list.note');
// F94: WhatsApp people who came from a Badda ad.
Route::post('/admin-tools/ad-leads', [AdLeadController::class, 'store'])->middleware('throttle:60,1')->name('admin.ad-leads');
Route::get('/admin-tools/pinless-outside-messenger', PinlessOutsideMessengerController::class)
    ->middleware('throttle:20,1')->name('admin.pinless-outside-messenger');

// F79: a shahidar's named box stickers, from a signed link in the app.
Route::get('/print/stickers/{batch}', BoxLabelController::class)->where('batch', '[a-z0-9-]+')->middleware('signed:relative')->name('stickers.print');

// F39: a customer's bill, from a link.
Route::get('/bill/{token}', [BillController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->name('bill.show');
// F222: a receipt photo for the admin team (session login)
// F222: the money pages moved under /admin/taka — old links (pushes, bookmarks, shared bills) still land.
Route::get('/admin/{page}/{rest?}', fn (string $page, ?string $rest = null) => redirect('/admin/taka/'.$page.($rest ? '/'.$rest : '')))
    ->whereIn('page', ['money', 'cash-box', 'reconcile', 'bills'])->where('rest', '.*');
Route::get('/admin-files/money-proof', MoneyProofController::class)->name('money-proof');

// F68: a cook drops her home pin from a link.
Route::get('/pin/{token}', [PinController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->name('pin.show');
Route::post('/pin/{token}', [PinController::class, 'store'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1')->name('pin.store');
Route::get('/pin/{token}/search', [PinController::class, 'search'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1')->name('pin.search');

// F81: privacy policy (and how to delete your data), linked from the Meta app.
Route::get('/privacy', fn () => view('legal.privacy', ['meta' => [
    'title' => 'গোপনীয়তা নীতি · দাওয়াত', 'description' => 'দাওয়াত কোন তথ্য রাখে, কেন রাখে, আর কীভাবে মুছে দিতে বলবেন।',
    'url' => url('/privacy'), 'canonical' => url('/privacy'), 'image' => null,
]]))->name('privacy');

// F204: our own office-lunch lead form (WhatsApp away message links here) → admin "অ্যাডের লিড".
Route::get('/office', [WebLeadController::class, 'show'])->name('lead.form');
Route::post('/office', [WebLeadController::class, 'store'])->middleware('throttle:10,1')->name('lead.store');
Route::get('/office/thanks', [WebLeadController::class, 'thanks'])->name('lead.thanks');

// Owner (24 Dec): the price calculator for customers — how a plate's price is made, box and delivery inside.
Route::get('/calculator', PriceCalculatorController::class)->middleware('throttle:60,1')->name('price-calculator');
Route::redirect('/dam', '/calculator');

// Shared post links get Open Graph tags so chat apps show the share card.
Route::get('/p/{id}', [SpaController::class, 'post'])->name('spa.post');

// F200: play a call recording (staff who may open "কল রেকর্ডিং" only). Must stay above the SPA catch-all.
Route::get('/admin-tools/call-recordings/{callRecording}/audio', function (CallRecording $callRecording) {
    abort_unless(CallRecordingResource::canAccess(), 403);
    abort_unless(Storage::disk('local')->exists($callRecording->path), 404);

    return Storage::disk('local')->response($callRecording->path, $callRecording->original_name, ['Cache-Control' => 'private, no-store']);
})->middleware('throttle:60,1')->name('admin.call-recordings.audio');

Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!(api|admin|livewire|filament|storage|build|up|pin|print|dav|\.well-known/carddav)(/|$)).*$')
    ->name('spa');
