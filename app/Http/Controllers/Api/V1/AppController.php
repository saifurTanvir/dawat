<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Services\Cx\CxIssues;
use App\Support\Contact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Owner (24 Dec): what the store apps need from the server — their settings, their phone's
 * notification token, the newest screens (live update), and deleting the account (the stores ask
 * that an app can do it).
 */
class AppController extends Controller
{
    /** Where the newest screens of each app are listed after every deploy (written by `npm run build:mobile:all`). */
    public static function bundlesDir(string $app): string
    {
        return public_path('app-bundles/'.$app);
    }

    public function config(): JsonResponse
    {
        return response()->json(['contact' => Contact::forJs()]);
    }

    public function device(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'app' => ['required', Rule::in(DeviceToken::APPS)],
            'platform' => ['required', Rule::in(['android', 'ios'])],
        ]);
        DeviceToken::updateOrCreate(['token_hash' => hash('sha256', $data['token'])],
            $data + ['user_id' => $request->user()->id, 'last_seen_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function forgetDevice(Request $request): JsonResponse
    {
        $request->validate(['app' => ['required', Rule::in(DeviceToken::APPS)]]);
        DeviceToken::where('user_id', $request->user()->id)->where('app', $request->input('app'))->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * The store apps' live update (Capgo updater, self-hosted). The app sends which screens it has
     * (version_name) and which app build it is (version_build); an older app build than the
     * screens need gets nothing and keeps working with what it has.
     */
    public function update(Request $request, string $app): JsonResponse
    {
        abort_unless(in_array($app, DeviceToken::APPS, true), 404);
        $file = self::bundlesDir($app).'/latest.json';
        $latest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! $latest || ($latest['version'] ?? null) === $request->input('version_name')) {
            return response()->json(['error' => 'no_new_version_available', 'message' => 'Up to date']);
        }
        if (version_compare((string) $request->input('version_build', '0'), (string) ($latest['native_min'] ?? '0'), '<')) {
            return response()->json(['error' => 'no_new_version_available', 'message' => 'This app build needs a store update for the newest screens']);
        }

        // The app refuses a bundle without its SHA-256 (Capgo updater), so the checksum always goes with it.
        $zip = self::bundlesDir($app).'/'.$latest['file'];
        $checksum = $latest['checksum'] ?? (is_file($zip) ? hash_file('sha256', $zip) : null);
        if (! $checksum) {
            return response()->json(['error' => 'no_new_version_available', 'message' => 'Bundle missing']);
        }

        return response()->json(['version' => $latest['version'], 'url' => url('app-bundles/'.$app.'/'.$latest['file']), 'checksum' => $checksum]);
    }

    /**
     * Account deletion asked from the app: signed out on every phone at once; the team removes the
     * account within 7 days (money records are kept as the law and the books need).
     */
    public function requestDeletion(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['deletion_requested_at' => now()])->save();
        CxIssues::raise('account_delete', 'অ্যাকাউন্ট মুছতে চান: '.($user->name ?: $user->phone),
            'অ্যাপ থেকে অ্যাকাউন্ট মোছার অনুরোধ — ৭ দিনের মধ্যে অ্যাডমিন থেকে মুছে দিন (টাকার হিসাব থাকবে)।', ['user_id' => $user->id]);
        DeviceToken::where('user_id', $user->id)->delete();
        $user->tokens()->delete();

        return response()->json(['ok' => true, 'message' => 'অনুরোধ পেয়েছি। ৭ দিনের মধ্যে আপনার অ্যাকাউন্ট মুছে দেওয়া হবে।']);
    }
}
