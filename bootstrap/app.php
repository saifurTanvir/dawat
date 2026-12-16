<?php

use App\Http\Controllers\DavController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\LogSlowRequests;
use App\Http\Middleware\TrackImpersonation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // F147: read-only CardDAV for the team's phone contacts — no session, no CSRF.
            $methods = ['GET', 'HEAD', 'OPTIONS', 'PROPFIND', 'REPORT', 'PUT', 'DELETE', 'PROPPATCH', 'MKCOL'];
            Route::match($methods, '/dav/{path?}', DavController::class)
                ->where('path', '.*')->middleware('throttle:120,1');
            Route::redirect('/.well-known/carddav', '/dav/', 301);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // F199: requests slower than 2 s go to storage/logs/slow-*.log.
        $middleware->prepend(LogSlowRequests::class);
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'impersonation' => TrackImpersonation::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
