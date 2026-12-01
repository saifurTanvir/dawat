<?php

namespace App\Models;

use App\Enums\CallRequestStatus;
use App\Filament\Resources\MessengerThreads\MessengerThreadResource;
use App\Services\Ads\BaddaAds;
use App\Services\Geo\FocusSplit;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * F66: someone the owner has to talk to himself ("আগে আমার সাথে কথা বলুন"),
 * from WhatsApp, Messenger, a comment or a call. Admins only.
 */
class CallRequest extends Model
{
    public const SOURCES = [
        'whatsapp' => 'WhatsApp',
        'messenger' => 'Messenger',
        'comment' => 'ফেসবুক কমেন্ট',
        'call' => 'ফোন কল',
        'other' => 'অন্য',
    ];

    /** F106: tags the owner filters the call list by. */
    public const TAG_BADDA_CUSTOMER = 'বাড্ডা গ্রাহক';

    public const TAG_CUSTOMER = 'অন্য এলাকার গ্রাহক';

    /** F108: tapped "আগ্রহী — কথা বলুন" on Messenger (maybe without a number). */
    public const TAG_TALK_BADDA = 'বাড্ডা · কথা বলতে চান (ক্লিক)';

    public const TAG_TALK = 'কথা বলতে চান (ক্লিক)';

    /** F128 (owner, 1 Dec): campaigns the call list can be filtered by. */
    public const CAMPAIGNS = [
        'office_trial' => 'অফিসে প্রথম লাঞ্চ — ২০ অফিস (বাড্ডা)',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => CallRequestStatus::class, 'notes' => 'array', 'done_at' => 'datetime', 'in_badda' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (CallRequest $request) {
            $request->phone = PhoneNumber::normalize($request->phone) ?? $request->phone;
            // F106: a would-be customer is tagged Badda or not, so the owner can call Badda first.
            if (! $request->tag && str_starts_with((string) $request->reason, 'নতুন গ্রাহক')) {
                $request->tag = preg_match(BaddaAds::BADDA_WORDS, (string) $request->reason) ? self::TAG_BADDA_CUSTOMER : self::TAG_CUSTOMER;
            }
            if ($request->tag === self::TAG_CUSTOMER && preg_match(BaddaAds::BADDA_WORDS, (string) $request->reason)) {
                $request->tag = self::TAG_BADDA_CUSTOMER;
            }
            // F106: Badda entries are what the call list shows by default.
            $kitchenArea = $request->user_id ? Kitchen::where('user_id', $request->user_id)->value('area_id') : null;
            $request->in_badda = in_array($request->tag, [self::TAG_BADDA_CUSTOMER, self::TAG_TALK_BADDA], true)
                || ($kitchenArea && in_array($kitchenArea, app(FocusSplit::class)->focusAreaIds()))
                || (bool) preg_match(BaddaAds::BADDA_WORDS, (string) $request->reason);
            // F128: someone from a campaign's ad — by their Messenger chat or a WhatsApp number noted from it.
            if (! $request->campaign) {
                $request->campaign = self::campaignFor($request);
            }
            if ($request->campaign) {
                $request->in_badda = true;
            }
            if ($request->isDirty('phone') || ! $request->user_id) {
                $request->user_id = $request->phone ? User::where('phone', $request->phone)->value('id') : null;
            }
        });
    }

    /** The campaign an entry belongs to, from where the person came. */
    public static function campaignFor(CallRequest $request): ?string
    {
        foreach (BaddaAds::ADS as $key => $ad) {
            $campaign = $ad['campaign'] ?? null;
            if (! $campaign) {
                continue;
            }
            $thread = $request->messenger_thread_id ? MessengerThread::find($request->messenger_thread_id) : null;
            if ($thread && BaddaAds::adKeyOf($thread) === $key) {
                return $campaign;
            }
            if ($request->phone && AdLead::query()->where('ad', $key)->where('channel', 'whatsapp')->where('phone', $request->phone)->exists()) {
                return $campaign;
            }
        }

        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    /** Not talked to yet (including "didn't pick up"). */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', CallRequestStatus::Done);
    }

    public function messengerThread(): BelongsTo
    {
        return $this->belongsTo(MessengerThread::class);
    }

    public function telUrl(): ?string
    {
        return $this->phone ? 'tel:+'.PhoneNumber::international($this->phone) : null;
    }

    /** Opens the chat in WhatsApp; the call button is right there. */
    public function whatsappUrl(): ?string
    {
        return $this->phone ? 'https://wa.me/'.PhoneNumber::international($this->phone) : null;
    }

    /** F108: the Messenger chat on the admin page (to read and answer), for entries from Messenger. */
    public function messengerUrl(): ?string
    {
        return $this->messenger_thread_id
            ? MessengerThreadResource::getUrl('index', ['tableAction' => 'chat', 'tableActionRecord' => $this->messenger_thread_id])
            : null;
    }

    /** "01XXXXXXXXX" or, without a number, where to reach them. */
    public function phoneLabel(): string
    {
        return $this->phone ?: 'নম্বর দেননি — Messenger-এ কথা বলুন';
    }

    /** Adds a note to the history, newest first. */
    public function addNote(string $body, ?User $by): void
    {
        $this->notes = [
            ['at' => now()->toIso8601String(), 'by' => $by?->name, 'body' => trim($body)],
            ...($this->notes ?? []),
        ];
    }

    public function latestNote(): ?string
    {
        return $this->notes[0]['body'] ?? null;
    }
}
