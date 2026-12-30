<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\AnswerMessenger;
use App\Models\MessengerThread;
use App\Services\Cx\CxIssues;
use App\Services\Messenger\Graph;
use App\Services\Messenger\WhatsApp;
use App\Services\Push\Push;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * F252 (owner, 30 Dec): Meta's WhatsApp Cloud API webhook (https://dawat.cloud/api/webhooks/whatsapp).
 * A message becomes a chat in the same list as Messenger; the same bot answers it.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $ok = $request->query('hub_mode') === 'subscribe' && WhatsApp::verifyToken() !== ''
            && hash_equals(WhatsApp::verifyToken(), (string) $request->query('hub_verify_token'));

        return $ok ? response((string) $request->query('hub_challenge')) : response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        abort_unless(WhatsApp::signed($request->getContent(), $request->header('X-Hub-Signature-256')), 403);
        if (! WhatsApp::on()) {
            return response('EVENT_RECEIVED'); // switched off (owner, 30 Dec): nothing is kept or answered
        }
        Cache::put('whatsapp:last-webhook', now()->toIso8601String(), now()->addDays(30));

        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }
                $value = (array) ($change['value'] ?? []);
                $names = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ((array) ($value['messages'] ?? []) as $m) {
                    $this->message((array) $m, $names->get((string) ($m['from'] ?? '')));
                }
                foreach ((array) ($value['statuses'] ?? []) as $st) {
                    $this->status((array) $st);
                }
            }
        }

        return response('EVENT_RECEIVED');
    }

    private function message(array $m, ?string $name): void
    {
        $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        if ($from === '' || ($m['type'] ?? null) === 'reaction') {
            return;
        }
        $thread = MessengerThread::firstOrCreate(['channel' => MessengerThread::WHATSAPP, 'psid' => $from]);
        $facts = $thread->facts ?? [];
        // On WhatsApp we already know her number.
        if (empty($facts['phone']) && ($phone = WhatsApp::localPhone($from))) {
            $thread->facts = [...$facts, 'phone' => $phone];
        }
        if (! $thread->name && filled($name)) {
            $thread->name = mb_substr((string) $name, 0, 120);
        }
        // F93-like: a chat that came from a click-to-WhatsApp ad carries the ad id.
        if (filled($m['referral']['source_id'] ?? null) && ($m['referral']['source_type'] ?? null) === 'ad') {
            $thread->facts = [...($thread->facts ?? []), 'ad_id' => (string) $m['referral']['source_id'], 'ad_at' => now()->toIso8601String()];
        }
        $thread->save();

        [$text, $attachments] = $this->content($m);
        try {
            $saved = $thread->messages()->create([
                'direction' => 'in', 'by' => 'person', 'mid' => mb_substr((string) ($m['id'] ?? ''), 0, 120) ?: null,
                'text' => $text !== null ? mb_substr($text, 0, 5000) : null, 'attachments' => $attachments ?: null,
            ])->id;
        } catch (UniqueConstraintViolationException) {
            return; // Meta sent the same message twice
        }
        $thread->forceFill(['last_in_at' => now(), 'send_error' => null])->save();

        if (Graph::botOn() && WhatsApp::on()) {
            AnswerMessenger::dispatch($thread->id, $saved)->delay(now()->addSeconds((int) config('services.messenger.wait', 6)));
        }
        $this->tellStaff($thread, $text);
    }

    /** @return array{0: ?string, 1: list<array>} what she wrote and what she attached */
    private function content(array $m): array
    {
        return match ($m['type'] ?? 'text') {
            'text' => [$m['text']['body'] ?? null, []],
            // A tapped button comes back as its title, like Messenger's quick replies.
            'interactive' => [$m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? null, []],
            'button' => [$m['button']['text'] ?? null, []],
            'location' => [$m['location']['name'] ?? null, [['type' => 'location', 'payload' => ['coordinates' => ['lat' => (float) ($m['location']['latitude'] ?? 0), 'long' => (float) ($m['location']['longitude'] ?? 0)]]]]],
            'image', 'video', 'audio', 'document', 'sticker' => [$m[$m['type']]['caption'] ?? null, [['type' => $m['type'] === 'sticker' ? 'image' : $m['type'], 'payload' => ['media_id' => (string) ($m[$m['type']]['id'] ?? '')]]]],
            default => [null, [['type' => (string) ($m['type'] ?? 'unknown'), 'payload' => []]]],
        };
    }

    /** A reply Meta could not deliver shows on the chat, like Messenger's send errors. */
    private function status(array $st): void
    {
        if (($st['status'] ?? null) !== 'failed') {
            return;
        }
        $thread = MessengerThread::where('channel', MessengerThread::WHATSAPP)->where('psid', preg_replace('/\D/', '', (string) ($st['recipient_id'] ?? '')))->first();
        $why = $st['errors'][0]['title'] ?? $st['errors'][0]['message'] ?? 'পৌঁছায়নি';
        $thread?->forceFill(['send_error' => mb_substr('WhatsApp: '.$why, 0, 250)])->save();
    }

    /** Like Messenger (F194): when no bot will answer, Customer Experience hears of it. */
    private function tellStaff(MessengerThread $thread, ?string $text): void
    {
        $botWill = Graph::botOn() && WhatsApp::on() && ! $thread->bot_off && ! $thread->paused_until?->isFuture();
        if ($botWill || ! Cache::add('messenger-told:'.$thread->id, 1, now()->addMinutes(10))) {
            return;
        }
        $who = $thread->name ?: 'কেউ একজন';
        $body = filled($text) ? mb_strimwidth(trim($text), 0, 90, '…') : 'ছবি বা ফাইল পাঠিয়েছেন';
        CxIssues::staff()->each(fn ($id) => Push::toUser($id, 'WhatsApp-এ নতুন মেসেজ — '.$who, $body, '/admin/messenger', 'messenger-'.$thread->id));
    }
}
