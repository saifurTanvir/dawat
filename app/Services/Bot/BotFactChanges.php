<?php

namespace App\Services\Bot;

use App\Filament\Resources\BotFactChanges\BotFactChangeResource;
use App\Models\BotFact;
use App\Models\BotFactChange;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F183 (owner, 11 Dec): admins change "বটের জ্ঞান" at once; anyone else's add or edit
 * waits as a request, the admins get a notification, and it reaches the bot only
 * after an admin approves it.
 */
class BotFactChanges
{
    public const FIELDS = ['topic', 'body', 'audience', 'feature', 'sort_order', 'is_active'];

    /** Saves at once for an admin; otherwise files a request. Returns the fact (unsaved when waiting). */
    public static function submit(User $by, ?BotFact $fact, array $data): BotFact
    {
        $data = self::clean($data);
        if ($by->isAdmin()) {
            $fact ??= new BotFact;
            $fact->fill($data)->save();

            return $fact;
        }

        $change = BotFactChange::create([
            'bot_fact_id' => $fact?->id,
            'action' => $fact ? 'update' : 'create',
            'data' => $data,
            'before' => $fact ? self::clean($fact->attributesToArray()) : null,
            'requested_by' => $by->id,
        ]);
        $who = $by->name ?: $by->phone;
        $title = 'বটের জ্ঞানে বদলের অনুরোধ';
        $body = $who.' — '.($fact ? 'বদলাতে চান' : 'নতুন যোগ করতে চান').': '.mb_strimwidth((string) $data['topic'], 0, 60, '…');
        $url = parse_url(BotFactChangeResource::getUrl(), PHP_URL_PATH) ?: '/admin';
        User::role(Roles::ADMIN)->pluck('id')
            ->each(fn ($id) => Push::toUser($id, $title, $body, $url, 'bot-fact-change-'.$change->id));

        return $fact ?? new BotFact($data);
    }

    public static function approve(BotFactChange $change, User $admin): BotFact
    {
        self::mustReview($change, $admin);

        return DB::transaction(function () use ($change, $admin) {
            if ($change->action === 'update') {
                $fact = BotFact::find($change->bot_fact_id);
                if (! $fact) {
                    throw ValidationException::withMessages(['change' => 'এই তথ্যটা এর মধ্যে মুছে ফেলা হয়েছে।']);
                }
            } else {
                $fact = new BotFact;
            }
            $fact->fill(self::clean($change->data))->save();
            $change->forceFill(['bot_fact_id' => $fact->id, 'status' => 'approved', 'reviewed_by' => $admin->id, 'reviewed_at' => now()])->save();
            self::tell($change, 'বটের জ্ঞানে আপনার বদল চালু হয়েছে', $change->data['topic'] ?? '');

            return $fact;
        });
    }

    public static function reject(BotFactChange $change, User $admin, ?string $note = null): void
    {
        self::mustReview($change, $admin);
        $change->forceFill(['status' => 'rejected', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null])->save();
        self::tell($change, 'বটের জ্ঞানে আপনার বদল নেওয়া হয়নি', trim(($change->data['topic'] ?? '').($note ? ' — '.$note : '')));
    }

    private static function mustReview(BotFactChange $change, User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw ValidationException::withMessages(['change' => 'শুধু অ্যাডমিন অনুমোদন দিতে পারেন।']);
        }
        if (! $change->isPending()) {
            throw ValidationException::withMessages(['change' => 'এটা আগেই দেখা হয়ে গেছে।']);
        }
    }

    private static function tell(BotFactChange $change, string $title, string $body): void
    {
        if ($change->requested_by) {
            Push::toUser($change->requested_by, $title, $body, parse_url(BotFactChangeResource::getUrl(), PHP_URL_PATH) ?: '/admin', 'bot-fact-change-'.$change->id);
        }
    }

    /** @return array<string, mixed> */
    private static function clean(array $data): array
    {
        $out = array_intersect_key($data, array_flip(self::FIELDS));
        if (array_key_exists('is_active', $out)) {
            $out['is_active'] = (bool) $out['is_active'];
        }
        if (array_key_exists('sort_order', $out)) {
            $out['sort_order'] = (int) $out['sort_order'];
        }

        return $out;
    }
}
