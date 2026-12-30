<?php

namespace App\Services\Messenger;

use App\Models\AppSetting;
use App\Models\MessengerThread;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * F255 (owner, 30 Dec): the bot's WhatsApp number through Meta's WhatsApp Cloud API — the same bot,
 * facts and chat list as Messenger. Speaks like Graph (send / markSeen / typing) so the Agent does
 * not care which one a chat is on. Settings only in shared/.env: WHATSAPP_TOKEN (a permanent system
 * user token), WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_VERIFY_TOKEN; the app secret is the Meta app's.
 */
class WhatsApp
{
    public static function configured(): bool
    {
        return filled(config('services.whatsapp.token')) && filled(config('services.whatsapp.phone_number_id'));
    }

    /**
     * Owner (30 Dec): everything is ready but switched OFF until an admin turns it on
     * (Messenger ও WhatsApp চ্যাট → "WhatsApp বট"). Off: nothing is read or sent on WhatsApp.
     */
    public static function on(): bool
    {
        return self::configured() && (bool) (AppSetting::get('whatsapp_bot')['on'] ?? false);
    }

    public static function setOn(bool $on, ?User $by = null): void
    {
        AppSetting::put('whatsapp_bot', ['on' => $on], $by);
    }

    public static function verifyToken(): string
    {
        return (string) (config('services.whatsapp.verify_token') ?: config('services.messenger.verify_token') ?: '');
    }

    public static function signed(string $body, ?string $header): bool
    {
        $secret = (string) (config('services.whatsapp.app_secret') ?: config('services.messenger.app_secret'));
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $header);
    }

    /** Her WhatsApp id ("8801712345678") as our phone ("01712345678"), when it is a Bangladesh number. */
    public static function localPhone(string $waId): ?string
    {
        $d = preg_replace('/\D/', '', $waId);

        return preg_match('/^8801[3-9]\d{8}$/', $d) ? substr($d, 2) : null;
    }

    /**
     * @param  array<string, string>  $quickReplies  payload => title; WhatsApp shows at most 3 buttons of 20 characters
     * @return string|null an error, or null when sent
     */
    public function send(string $to, string $text, array $quickReplies = []): ?string
    {
        $text = mb_substr($text, 0, 4000);
        // Messenger's one-tap "send my phone number" has no WhatsApp twin — we already have her number.
        unset($quickReplies[Agent::PHONE_PAYLOAD]);
        $payload = $quickReplies
            ? ['type' => 'interactive', 'interactive' => [
                'type' => 'button', 'body' => ['text' => mb_substr($text, 0, 1024)],
                'action' => ['buttons' => collect($quickReplies)->take(3)->map(fn ($title, $id) => ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => mb_substr($title, 0, 20)]])->values()->all()],
            ]]
            : ['type' => 'text', 'text' => ['body' => $text, 'preview_url' => false]];

        return $this->post(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to] + $payload);
    }

    /** Blue ticks on her last message (WhatsApp marks by message id, not by person). */
    public function markSeen(string $to): void
    {
        $wamid = MessengerThread::where('channel', MessengerThread::WHATSAPP)->where('psid', $to)->first()
            ?->messages()->where('direction', 'in')->whereNotNull('mid')->latest('id')->value('mid');
        if ($wamid) {
            $this->post(['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $wamid]);
        }
    }

    public function typing(string $to): void
    {
        // WhatsApp's typing dots go with a read receipt — markSeen already showed she was read.
    }

    private function post(array $payload): ?string
    {
        if (! self::configured()) {
            return 'WhatsApp এখনো সার্ভারে বসানো হয়নি';
        }
        if (! self::on()) {
            return 'WhatsApp বট বন্ধ আছে';
        }
        try {
            $r = Http::timeout(10)->acceptJson()->withToken((string) config('services.whatsapp.token'))
                ->post(rtrim((string) config('services.whatsapp.graph'), '/').'/'.config('services.whatsapp.phone_number_id').'/messages', $payload);
        } catch (ConnectionException) {
            return 'Meta-র সার্ভারে পৌঁছানো যায়নি';
        }
        if ($r->failed()) {
            Log::warning('WhatsApp send failed', ['status' => $r->status(), 'code' => $r->json('error.code')]);

            return mb_substr('Meta: '.($r->json('error.message') ?: 'error '.$r->status()), 0, 250);
        }

        return null;
    }
}
