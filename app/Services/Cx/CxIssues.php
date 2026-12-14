<?php

namespace App\Services\Cx;

use App\Models\CxIssue;
use App\Models\MealChoice;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\AdminFeatures;
use App\Support\Roles;
use Illuminate\Support\Collection;

/**
 * F188 (owner, 12 Dec): customer and cook problems go to Customer Experience — a customer
 * not eating, a cook not cooking, food not liked, guest meals. Each is a row they call
 * about, write remarks on and close; they hear of it at once, and admins hear of any
 * left open for 30 minutes.
 */
class CxIssues
{
    public const ESCALATE_AFTER_MINUTES = 30;

    /** @param  array<string, mixed>  $attrs */
    public static function raise(string $kind, string $title, ?string $body = null, array $attrs = [], bool $open = true): CxIssue
    {
        $issue = CxIssue::create([
            'kind' => $kind, 'title' => mb_substr($title, 0, 160), 'body' => $body,
            'status' => $open ? 'open' : 'handled', 'handled_at' => $open ? null : now(),
        ] + $attrs);
        self::tell($issue->title, (string) $body, 'cx-'.$issue->id);

        return $issue;
    }

    /** One issue per thing: a later change to the same choice updates it instead of adding another. */
    public static function forChoice(MealChoice $choice, string $kind, string $title, ?string $body): CxIssue
    {
        $issue = CxIssue::where('meal_choice_id', $choice->id)->first();
        if ($issue) {
            $issue->forceFill(['kind' => $kind, 'title' => mb_substr($title, 0, 160), 'body' => $body, 'status' => 'open', 'handled_at' => null, 'handled_by' => null, 'note' => null, 'alerted_at' => null])->save();
            self::tell($issue->title, (string) $body, 'cx-'.$issue->id);

            return $issue;
        }

        return self::raise($kind, $title, $body, [
            'meal_choice_id' => $choice->id, 'customer_id' => $choice->customer_id, 'kitchen_id' => $choice->kitchen_id,
            'service_date' => $choice->service_date, 'meal_slot' => $choice->meal_slot,
        ]);
    }

    public static function handle(CxIssue $issue, User $by, ?string $note): void
    {
        $issue->forceFill(['status' => 'handled', 'handled_by' => $by->id, 'handled_at' => now(), 'note' => filled($note) ? mb_substr(trim($note), 0, 300) : null])->save();
        if ($issue->meal_choice_id) {
            MealChoice::whereKey($issue->meal_choice_id)->update(['status' => 'handled', 'handled_by' => $by->id, 'handled_at' => now(), 'handled_note' => $issue->note]);
        }
    }

    /** Customer Experience staff (admins when there are none). @return Collection<int, int> */
    public static function staff(): Collection
    {
        $ids = User::permission(AdminFeatures::PREFIX.'cx')->pluck('id');

        return $ids->isNotEmpty() ? $ids : User::role(Roles::ADMIN)->pluck('id');
    }

    public static function tell(string $title, string $body, string $tag): void
    {
        self::staff()->each(fn ($id) => Push::toUser($id, $title, $body, '/admin/cx-issues', $tag));
    }

    /** Only for information: the box is already cancelled or moved, nothing is left to do. */
    public const NO_ESCALATE = ['skip', 'pick'];

    /**
     * Every few minutes: admins hear of problems nobody has taken up for half an hour.
     * Fix (owner, 14 Dec): never a second push to someone who already got the first one —
     * when nobody has Customer Experience the admins were told at once, so they are not
     * told again; and "খাবেন না" / "অন্য গৃহিণীর খাবার" need no chasing.
     */
    public static function escalate(): int
    {
        $late = CxIssue::where('status', 'open')->whereNull('alerted_at')->where('created_at', '<=', now()->subMinutes(self::ESCALATE_AFTER_MINUTES))->get();
        $toldFirst = self::staff();
        $admins = User::role(Roles::ADMIN)->pluck('id')->diff($toldFirst)->values();
        $sent = 0;
        foreach ($late as $issue) {
            if (! in_array($issue->kind, self::NO_ESCALATE, true)) {
                $admins->each(fn ($id) => Push::toUser($id, '৩০ মিনিট ধরে খোলা: '.$issue->kindLabel(), $issue->title, '/admin/cx-issues', 'cx-late-'.$issue->id));
                $sent += $admins->isNotEmpty() ? 1 : 0;
            }
            $issue->forceFill(['alerted_at' => now()])->save();
        }

        return $sent;
    }
}
