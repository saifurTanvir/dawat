<?php

namespace App\Services\Messenger;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** F80: the little of Meta's Graph API the bot needs: send a text, read a name. */
class Graph
{
    /** Marks our own sends, so their echoes are not taken for a person on the page. */
    public const METADATA = 'dawat-bot';

    /** The admin's on/off switch for the bot (kept in app_settings). */
    public static function botOn(): bool
    {
        return (bool) (AppSetting::get('messenger')['auto_reply'] ?? false);
    }

    public static function setBot(bool $on, ?User $by = null): void
    {
        AppSetting::put('messenger', [...AppSetting::get('messenger'), 'auto_reply' => $on], $by);
    }

    public static function configured(): bool
    {
        return filled(self::pageToken()) && filled(config('services.messenger.app_secret'));
    }

    /** The page token an admin saved in the panel (kept encrypted), else the one in .env. */
    public static function pageToken(): string
    {
        $saved = AppSetting::get('messenger')['page_token'] ?? null;
        if (is_string($saved) && $saved !== '') {
            try {
                return Crypt::decryptString($saved);
            } catch (DecryptException) {
                // fall back to .env
            }
        }

        return (string) config('services.messenger.page_token');
    }

    public static function savePageToken(string $token, ?User $by = null): void
    {
        AppSetting::put('messenger', [...AppSetting::get('messenger'), 'page_token' => Crypt::encryptString(trim($token))], $by);
    }

    /**
     * If the saved token is a user token, swap it for the page's own token.
     * True when a different token was saved.
     */
    public static function healToken(): bool
    {
        $current = self::pageToken();
        if ($current === '') {
            return false;
        }
        $check = self::checkToken($current);
        if ($check['ok'] && $check['token'] && $check['token'] !== $current) {
            self::savePageToken($check['token']);

            return true;
        }

        return false;
    }

    /** The Facebook page the bot answers for. */
    public const PAGE_ID = '1482964881559150';

    /** F85: Meta threw the page token out (password change etc.) — admins see a reconnect button. */
    public static function flagTokenProblem(string $why): void
    {
        cache()->put('messenger:token-problem', ['at' => now()->toIso8601String(), 'why' => mb_substr($why, 0, 200)], now()->addDays(7));
    }

    /** @return array{at: string, why: string}|null */
    public static function tokenProblem(): ?array
    {
        return cache()->get('messenger:token-problem');
    }

    public static function clearTokenProblem(): void
    {
        cache()->forget('messenger:token-problem');
    }

    /**
     * What Meta says about a token. A user token (Graph API Explorer's default)
     * is swapped for the page's own token, so pasting either one works.
     *
     * @return array{ok: bool, name: ?string, error: ?string, token: ?string}
     */
    public static function checkToken(string $token, bool $exchange = true): array
    {
        $token = trim($token);
        $graph = config('services.messenger.graph');
        $fail = fn (string $e) => ['ok' => false, 'name' => null, 'error' => $e, 'token' => null];
        try {
            $me = Http::timeout(10)->get($graph.'/me', ['fields' => 'id,name', 'metadata' => 1, 'access_token' => $token]);
            if ($me->failed() || ! $me->json('id')) {
                return $fail('Meta: '.($me->json('error.message') ?: 'error '.$me->status()));
            }
            if ($me->json('metadata.type') === 'page' || (string) $me->json('id') === self::PAGE_ID) {
                return ['ok' => true, 'name' => $me->json('name'), 'error' => null, 'token' => $token];
            }
            // A user token: make it long-lived first (F196) — a page token taken from a
            // long-lived user token never expires; one from Explorer's short token dies in ~1 hour.
            $token = $exchange ? self::longLived($token) : $token;
            // Then take this page's token from the pages the person manages.
            $pages = Http::timeout(10)->get($graph.'/me/accounts', ['fields' => 'id,name,access_token', 'limit' => 100, 'access_token' => $token]);
        } catch (ConnectionException) {
            return $fail('Meta-র সার্ভারে পৌঁছানো যায়নি');
        }
        $page = collect($pages->json('data', []))->first(fn ($p) => (string) ($p['id'] ?? '') === self::PAGE_ID)
            ?? (count($pages->json('data', [])) === 1 ? $pages->json('data.0') : null);
        if (! $page) {
            // Pages reached through the business portfolio are not always in /me/accounts — ask the page itself.
            try {
                $direct = Http::timeout(10)->get($graph.'/'.self::PAGE_ID, ['fields' => 'id,name,access_token', 'access_token' => $token]);
                $page = $direct->json('access_token') ? $direct->json() : null;
            } catch (ConnectionException) {
                $page = null;
            }
        }
        if (! $page || empty($page['access_token'])) {
            return $fail('এটা পেজের টোকেন নয়, আর এই টোকেন দিয়ে দাওয়াত পেজটা পাওয়া গেল না। Explorer-এ "User or Page" থেকে দাওয়াত পেজ বেছে নিন।');
        }

        return ['ok' => true, 'name' => $page['name'] ?? null, 'error' => null, 'token' => $page['access_token']];
    }

    /** F196: swap a short user token for a 60-day one; the same token back if that fails. */
    public static function longLived(string $token): string
    {
        $appId = (string) config('services.messenger.app_id');
        $secret = (string) config('services.messenger.app_secret');
        if ($appId === '' || $secret === '') {
            return $token;
        }
        try {
            $r = Http::timeout(10)->get(config('services.messenger.graph').'/oauth/access_token', [
                'grant_type' => 'fb_exchange_token', 'client_id' => $appId,
                'client_secret' => $secret, 'fb_exchange_token' => $token,
            ]);
        } catch (ConnectionException) {
            return $token;
        }

        return (string) ($r->json('access_token') ?: $token);
    }

    public static function verifyToken(): string
    {
        return (string) (config('services.messenger.verify_token')
            ?: substr(hash_hmac('sha256', 'messenger-webhook', (string) config('app.key')), 0, 32));
    }

    /** True when Meta signed this body with our app secret. */
    public static function signed(string $body, ?string $header): bool
    {
        $secret = (string) config('services.messenger.app_secret');
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $header);
    }

    /** @return string|null error text, null when sent */
    public function send(string $psid, string $text, array $quickReplies = []): ?string
    {
        $message = ['text' => mb_substr($text, 0, 1900), 'metadata' => self::METADATA];
        if ($quickReplies) {
            // F107: tap-to-answer buttons under the message (title at most 20 characters).
            // Owner, 2 Dec: Agent::PHONE_PAYLOAD is Messenger's own one-tap "send my phone number" button.
            $message['quick_replies'] = collect($quickReplies)->map(fn ($title, $payload) => $payload === Agent::PHONE_PAYLOAD
                ? ['content_type' => 'user_phone_number']
                : ['content_type' => 'text', 'title' => mb_substr($title, 0, 20), 'payload' => $payload],
            )->values()->all();
        }

        return $this->post(['recipient' => ['id' => $psid], 'messaging_type' => 'RESPONSE', 'message' => $message]);
    }

    /** Marks her chat as read on the page, so Business Suite does not keep it "unread" after we answer. */
    public function markSeen(string $psid): void
    {
        $this->post(['recipient' => ['id' => $psid], 'sender_action' => 'mark_seen']);
    }

    public function typing(string $psid): void
    {
        $this->post(['recipient' => ['id' => $psid], 'sender_action' => 'typing_on']);
    }

    /** Their Facebook name, when Meta shares it. */
    public function name(string $psid): ?string
    {
        try {
            $r = Http::timeout(8)->get(config('services.messenger.graph').'/'.$psid, [
                'fields' => 'first_name,last_name', 'access_token' => self::pageToken(),
            ]);
        } catch (ConnectionException) {
            return null;
        }
        $name = trim($r->json('first_name', '').' '.$r->json('last_name', ''));

        return $r->successful() && $name !== '' ? mb_substr($name, 0, 120) : null;
    }

    private function post(array $payload, bool $retried = false): ?string
    {
        try {
            $r = Http::timeout(10)->acceptJson()
                ->post(config('services.messenger.graph').'/me/messages?access_token='.urlencode(self::pageToken()), $payload);
        } catch (ConnectionException) {
            return 'Meta-র সার্ভারে পৌঁছানো যায়নি';
        }
        if ($r->failed() && ! $retried && in_array((int) $r->json('error.code'), [10, 190, 200], true) && self::healToken()) {
            return $this->post($payload, true);
        }
        if ($r->failed() && (int) $r->json('error.code') === 190) {
            self::flagTokenProblem((string) $r->json('error.message'));
        }
        if ($r->failed()) {
            Log::warning('Messenger send failed', ['status' => $r->status(), 'code' => $r->json('error.code'), 'sub' => $r->json('error.error_subcode')]);

            return mb_substr('Meta: '.($r->json('error.message') ?: 'error '.$r->status()), 0, 250);
        }

        return null;
    }
}
