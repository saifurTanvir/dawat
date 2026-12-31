<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Owner (26 Dec, F244): until the Play Store has the apps, customers install the Android app
 * from our own site. The "Build Android app" workflow puts each signed APK on the server
 * (shared storage, so deploys keep it): app-downloads/dawat-<app>.apk and its .json.
 * iPhones cannot open an APK — they install the site itself from Safari (/app).
 */
class AppDownloadController extends Controller
{
    public const APPS = ['customer', 'cook', 'delivery'];

    private const DIR = 'app-downloads';

    public static function info(string $app): ?array
    {
        $disk = Storage::disk('local');
        if (! in_array($app, self::APPS, true) || ! $disk->exists(self::DIR."/dawat-$app.apk")) {
            return null;
        }
        $meta = json_decode((string) ($disk->exists(self::DIR."/dawat-$app.json") ? $disk->get(self::DIR."/dawat-$app.json") : ''), true) ?: [];

        return [
            'url' => url("/app/android/$app.apk"),
            'size_mb' => round($disk->size(self::DIR."/dawat-$app.apk") / 1048576, 1),
            'version' => (string) ($meta['version'] ?? ''),
            'built_at' => (string) ($meta['built_at'] ?? ''),
        ];
    }

    public function show(string $app): JsonResponse
    {
        return response()->json(['android' => self::info($app)])->header('Cache-Control', 'public, max-age=300');
    }

    public function download(string $app): BinaryFileResponse
    {
        abort_unless(self::info($app), 404);

        return response()->download(Storage::disk('local')->path(self::DIR."/dawat-$app.apk"), "dawat-$app.apk", [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /**
     * F256: the signed Play Store bundle (.aab) of the last build, for uploading in Play Console.
     * The same app as the public APK, so nothing secret; Play Console's page may fetch it (CORS).
     */
    public function bundle(string $app): BinaryFileResponse
    {
        $path = self::DIR."/dawat-$app.aab";
        abort_unless(in_array($app, self::APPS, true) && Storage::disk('local')->exists($path), 404);

        return response()->download(Storage::disk('local')->path($path), "dawat-$app.aab", [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-cache',
            'Access-Control-Allow-Origin' => 'https://play.google.com',
        ]);
    }
}
