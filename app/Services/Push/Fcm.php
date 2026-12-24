<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Owner (24 Dec): notifications to the store apps through Firebase Cloud Messaging (free; Apple
 * phones too, through Firebase's link to Apple). The service-account key lives only in the
 * server's .env (FCM_SERVICE_ACCOUNT, base64 of the JSON Firebase gives) — never in the repo.
 */
final class Fcm
{
    public static function enabled(): bool
    {
        return self::account() !== null;
    }

    /** @return ?array{project_id: string, client_email: string, private_key: string} */
    private static function account(): ?array
    {
        $raw = (string) config('services.fcm.service_account');
        if ($raw === '') {
            return null;
        }
        $json = json_decode(str_starts_with(ltrim($raw), '{') ? $raw : (string) base64_decode($raw, true), true);

        return is_array($json) && isset($json['project_id'], $json['client_email'], $json['private_key']) ? $json : null;
    }

    private static function accessToken(array $acc): ?string
    {
        return Cache::remember('fcm:token:'.$acc['client_email'], 3000, function () use ($acc) {
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode(['iss' => $acc['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
            openssl_sign("$head.$claims", $sig, $acc['private_key'], OPENSSL_ALGO_SHA256);
            $res = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$head.$claims.".$b64($sig),
            ]);

            return $res->successful() ? $res->json('access_token') : null;
        });
    }

    /** Sends to every phone of this person that has the app the page belongs to. Returns how many went. */
    public static function send(int $userId, string $title, string $body, string $url, ?string $tag = null): int
    {
        $acc = self::account();
        $tokens = DeviceToken::where('user_id', $userId)->where('app', DeviceToken::appFor($url))->get();
        if (! $acc || $tokens->isEmpty() || ! ($bearer = self::accessToken($acc))) {
            return 0;
        }
        $sent = 0;
        foreach ($tokens as $t) {
            $res = Http::withToken($bearer)->timeout(15)->post("https://fcm.googleapis.com/v1/projects/{$acc['project_id']}/messages:send", ['message' => [
                'token' => $t->token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => ['url' => $url, 'tag' => (string) $tag],
                'android' => ['priority' => 'high', 'notification' => array_filter(['tag' => $tag])],
                'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
            ]]);
            if ($res->successful()) {
                $sent++;
            } elseif (in_array($res->json('error.status'), ['NOT_FOUND', 'UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                $t->delete(); // the app was removed or the token is stale
            } else {
                Log::warning('fcm send failed', ['status' => $res->status(), 'error' => $res->json('error.status')]);
            }
        }

        return $sent;
    }
}
