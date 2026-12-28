<?php

namespace App\Services\Staff;

use App\Enums\StaffTaskStatus;
use App\Filament\Resources\Staff\StaffResource;
use App\Models\Order;
use App\Models\StaffSession;
use App\Models\StaffTask;
use App\Models\StaffTaskComment;
use App\Models\StaffTaskRepeat;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\ContactHours;
use App\Support\DhakaTime;
use App\Support\Roles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owner (24 Dec): the team's daily tasks. The admin gives each person a numbered list in the morning;
 * the person says "অনলাইন" when they sit down and "অফলাইন" on a break, and moves each task along
 * (চলছে, কতটা হলো, শেষ) — the admins get a push for every change. What is not finished by night comes
 * again on the next day's list, marked red, until it is done or the admin takes it off.
 */
final class StaffTasks
{
    public static function today(): string
    {
        return now(DhakaTime::TZ)->toDateString();
    }

    /** Everyone on the team who can sign in to the panel. @return Collection<int, User> */
    public static function team(): Collection
    {
        return StaffResource::getEloquentQuery()->orderBy('name')->get()->reject(fn (User $u) => $u->isBlocked())->values();
    }

    /**
     * One task per line ("১. …", "- …" and blank lines are fine), after the person's tasks already on that day.
     *
     * @return Collection<int, StaffTask>
     */
    public static function assign(User $to, string $day, string $lines, ?User $by, ?string $details = null, ?int $estimate = null, ?string $dueOn = null, bool $ongoing = false): Collection
    {
        $titles = collect(preg_split('/\R/u', $lines))
            ->map(fn ($l) => trim(preg_replace('/^\s*(?:[0-9০-৯]+\s*[.)।:-]|[-*•])\s*/u', '', (string) $l)))
            ->filter(fn ($l) => $l !== '')->values();
        $pos = (int) StaffTask::where('user_id', $to->id)->whereDate('day', $day)->max('position');

        $tasks = collect();
        foreach ($titles as $t) {
            // F245: "লিফলেট প্রিন্ট — ১ঘ" — a time at the end of a line is that task's own estimate
            [$t, $own] = self::splitEstimate($t);
            $tasks->push(StaffTask::create([
                'user_id' => $to->id, 'day' => $day, 'first_day' => $day, 'position' => ++$pos, 'title' => mb_substr($t, 0, 500),
                'details' => $details, 'status' => StaffTaskStatus::Todo, 'assigned_by' => $by?->id, // F248: the description goes on every task given together
                'estimate_minutes' => $own ?? $estimate, 'due_on' => $ongoing ? null : $dueOn, 'ongoing' => $ongoing,
            ]));
        }

        if ($tasks->isNotEmpty() && $by?->id !== $to->id) {
            Push::toUser($to, 'নতুন কাজ: '.Order::banglaDigits($tasks->count()).'টা', $tasks->pluck('title')->take(3)->implode(' · '), '/admin/my-tasks', 'staff-tasks-'.$to->id);
        }

        return $tasks;
    }

    /** The person (or an admin) moves a task along. Admins hear about it. */
    public static function update(StaffTask $task, User $by, StaffTaskStatus $status, ?int $progress = null, ?string $note = null): StaffTask
    {
        $progress = $status === StaffTaskStatus::Done ? 100 : max(0, min(100, $progress ?? $task->progress));
        if ($status === StaffTaskStatus::Doing && $progress >= 100) {
            $progress = 90;
        }
        $note = filled($note) ? trim($note) : null;

        $task->forceFill(['status' => $status, 'progress' => $progress, 'note' => $note ?? $task->note, 'status_at' => now()])->save();
        $task->updates()->create(['user_id' => $by->id, 'status' => $status, 'progress' => $progress, 'note' => $note]);

        if ($by->id === $task->user_id) {
            $line = Order::banglaDigits($task->position).'. '.$task->title;
            self::tellAdmins($by, ($by->name ?: $by->phone).': '.$status->label().($status === StaffTaskStatus::Doing ? ' ('.Order::banglaDigits($progress).'%)' : ''),
                $line.($note ? ' — '.$note : ''), 'staff-task-'.$task->id);
        }

        return $task;
    }

    /**
     * Every open task of an earlier day comes onto today's list, first, marked as carried.
     * Safe to run again: a task is carried once (carried_at), so one the admin took off stays off.
     */
    public static function carryForward(?string $today = null): int
    {
        $today ??= self::today();
        $n = 0;
        $old = StaffTask::whereDate('day', '<', $today)->whereNull('carried_at')
            ->whereNull('repeat_id') // F248: a repeating task comes again by itself — the missed one stays "করা হয়নি" on its day
            ->whereIn('status', [StaffTaskStatus::Todo->value, StaffTaskStatus::Doing->value])
            ->orderBy('day')->orderBy('position')->get();

        foreach ($old->groupBy('user_id') as $userId => $tasks) {
            DB::transaction(function () use ($tasks, $today, $userId, &$n) {
                $mine = StaffTask::where('user_id', $userId)->whereDate('day', $today)->orderBy('position')->get();
                $kept = [];
                foreach ($tasks as $t) {
                    if (StaffTask::whereKey($t->id)->whereNull('carried_at')->update(['carried_at' => now()]) !== 1) {
                        continue;
                    }
                    $kept[] = StaffTask::create([
                        'user_id' => $userId, 'day' => $today, 'first_day' => $t->first_day, 'position' => 0, 'title' => $t->title, 'details' => $t->details,
                        'status' => $t->status, 'progress' => $t->progress, 'note' => $t->note, 'assigned_by' => $t->assigned_by, 'carried_from_id' => $t->id,
                        // F245: the ticket's times go with it
                        'estimate_minutes' => $t->estimate_minutes, 'due_on' => $t->due_on, 'ongoing' => $t->ongoing, 'spent_minutes' => $t->spent_minutes,
                        'started_at' => $t->started_at, 'ended_at' => $t->ended_at,
                    ]);
                    $n++;
                }
                // Carried ones first, then today's, numbered 1, 2, 3 …
                $pos = 0;
                foreach ([...$kept, ...$mine] as $t) {
                    $t->forceFill(['position' => ++$pos])->saveQuietly();
                }
            });
        }

        self::closeOldSessions();

        return $n;
    }

    public static function openSession(User $user): ?StaffSession
    {
        return StaffSession::where('user_id', $user->id)->whereNull('ended_at')->latest('started_at')->first();
    }

    public static function goOnline(User $user): StaffSession
    {
        self::closeOldSessions();
        if ($open = self::openSession($user)) {
            return $open;
        }
        $s = StaffSession::create(['user_id' => $user->id, 'started_at' => now()]);
        self::tellAdmins($user, ($user->name ?: $user->phone).' অনলাইন', 'কাজ শুরু করলেন · '.self::clock(now()), 'staff-online-'.$user->id);

        return $s;
    }

    public static function goOffline(User $user): void
    {
        if (! $open = self::openSession($user)) {
            return;
        }
        $open->forceFill(['ended_at' => now()])->save();
        self::tellAdmins($user, ($user->name ?: $user->phone).' অফলাইন', 'বিরতি/শেষ · '.self::clock(now()).' · আজ মোট '.self::duration(self::minutesOn($user->id, self::today())), 'staff-online-'.$user->id);
    }

    /** Somebody who forgot "অফলাইন" is taken off at the end of that day. */
    public static function closeOldSessions(): void
    {
        $todayStart = Carbon::parse(self::today(), DhakaTime::TZ)->startOfDay()->utc();
        StaffSession::whereNull('ended_at')->where('started_at', '<', $todayStart)->get()->each(function (StaffSession $s) {
            $s->forceFill(['ended_at' => $s->started_at->copy()->timezone(DhakaTime::TZ)->endOfDay()->utc()])->save();
        });
    }

    /** Minutes online on a day (Dhaka). */
    public static function minutesOn(int $userId, string $day): int
    {
        $from = Carbon::parse($day, DhakaTime::TZ)->startOfDay()->utc();
        $to = $from->copy()->addDay();

        return (int) StaffSession::where('user_id', $userId)->where('started_at', '<', $to)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->get()
            ->sum(fn (StaffSession $s) => max(0, (int) floor(($s->started_at->max($from))->diffInSeconds(($s->ended_at ?? now())->min($to, now())) / 60)));
    }

    /**
     * One line per team member for the admin's board.
     *
     * @return Collection<int, array{user: User, online: bool, since: ?Carbon, minutes: int, total: int, done: int, carried: int, first: ?Carbon}>
     */
    public static function board(string $day): Collection
    {
        $tasks = StaffTask::whereDate('day', $day)->get()->groupBy('user_id');
        $firsts = StaffSession::query()->selectRaw('user_id, min(started_at) as first')
            ->whereBetween('started_at', [Carbon::parse($day, DhakaTime::TZ)->startOfDay()->utc(), Carbon::parse($day, DhakaTime::TZ)->endOfDay()->utc()])
            ->groupBy('user_id')->pluck('first', 'user_id');
        $isToday = $day === self::today();

        return self::team()->map(function (User $u) use ($tasks, $day, $isToday, $firsts) {
            $mine = $tasks->get($u->id, collect())->reject(fn (StaffTask $t) => $t->status === StaffTaskStatus::Dropped);
            $open = $isToday ? self::openSession($u) : null;

            return [
                'user' => $u,
                'online' => (bool) $open,
                'since' => $open?->started_at,
                'first' => isset($firsts[$u->id]) ? Carbon::parse($firsts[$u->id]) : null,
                'minutes' => self::minutesOn($u->id, $day),
                'total' => $mine->count(),
                'done' => $mine->where('status', StaffTaskStatus::Done)->count(),
                'carried' => $mine->filter->isCarried()->count(),
            ];
        })->filter(fn (array $r) => $r['total'] > 0 || $r['minutes'] > 0 || $r['online'] || ! $r['user']->isAdmin())->values();
    }

    /**
     * F248: a copy of a task for other people (or another day) — title, description, estimate and
     * deadline; it starts fresh (শুরু হয়নি, no times written).
     *
     * @param  list<int>  $userIds
     */
    public static function copy(StaffTask $t, array $userIds, string $day, ?User $by): int
    {
        $n = 0;
        foreach (User::whereIn('id', $userIds)->get() as $u) {
            $n += self::assign($u, $day, str_replace(["\r", "\n"], ' ', $t->title), $by, $t->details, $t->estimate_minutes, $t->due_on?->toDateString(), (bool) $t->ongoing)->count();
        }

        return $n;
    }

    /**
     * F248: every active repeat whose time has come today gets its task (once per time slot — the
     * unique key keeps a slot from being made twice). Missed slots of earlier days are not made.
     *
     * @return int tasks made
     */
    public static function runRepeats(?Carbon $now = null): int
    {
        $now ??= now();
        $day = $now->copy()->timezone(DhakaTime::TZ)->toDateString();
        $n = 0;
        StaffTaskRepeat::with('user')->where('active', true)->whereDate('starts_on', '<=', $day)->get()
            ->each(function (StaffTaskRepeat $r) use ($day, $now, &$n) {
                if (! $r->user || $r->user->isBlocked() || ! $r->user->isTeam()) {
                    return;
                }
                $many = $r->times === 'hourly';
                foreach ($r->slots($day) as $slot) {
                    if ($slot->gt($now) || StaffTask::where('repeat_id', $r->id)->where('repeat_slot', $slot->copy()->utc())->exists()) {
                        continue;
                    }
                    try {
                        $pos = (int) StaffTask::where('user_id', $r->user_id)->whereDate('day', $day)->max('position');
                        $task = StaffTask::create([
                            'user_id' => $r->user_id, 'day' => $day, 'first_day' => $day, 'position' => $pos + 1,
                            'title' => mb_substr($r->title.($many ? ' ('.self::clock($slot).')' : ''), 0, 500), 'details' => $r->details,
                            'status' => StaffTaskStatus::Todo, 'assigned_by' => $r->created_by, 'estimate_minutes' => $r->estimate_minutes,
                            'due_on' => $day, 'repeat_id' => $r->id, 'repeat_slot' => $slot->copy()->utc(),
                        ]);
                    } catch (UniqueConstraintViolationException) {
                        continue; // made by a run at the same moment
                    }
                    Push::toUser($r->user, 'নিয়মিত কাজ', $task->title, '/admin/my-tasks', 'staff-repeat-'.$r->id);
                    $n++;
                }
            });

        return $n;
    }

    /** F251: the ticket's page. */
    public static function ticketUrl(StaffTask $t): string
    {
        return '/admin/ticket?id='.$t->root()->id;
    }

    /**
     * F251: a comment on the ticket — open or closed. The person, whoever gave it and everyone who
     * commented before hear of it (not the writer).
     */
    public static function comment(StaffTask $t, User $by, string $body): StaffTaskComment
    {
        $root = $t->root();
        $c = $root->comments()->create(['user_id' => $by->id, 'body' => mb_substr(trim($body), 0, 4000)]);
        $now = self::latest($root->id) ?? $root;
        $ids = collect([$now->user_id, $now->assigned_by, $root->assigned_by])
            ->merge($root->comments()->pluck('user_id'))->filter()->unique()->reject(fn ($id) => $id === $by->id);
        foreach (User::whereIn('id', $ids)->get() as $u) {
            Push::toUser($u, $root->key().' — '.($by->name ?: $by->phone), mb_strimwidth(trim($body), 0, 120, '…'), self::ticketUrl($root), 'staff-ticket-'.$root->id);
        }

        return $c;
    }

    /** F247: a task as it stands now — the last day it was carried to. */
    public static function latest(?int $taskId): ?StaffTask
    {
        $task = $taskId ? StaffTask::find($taskId) : null;
        for ($i = 0; $task && $i < 400; $i++) {
            $next = StaffTask::where('carried_from_id', $task->id)->first();
            if (! $next) {
                break;
            }
            $task = $next;
        }

        return $task;
    }

    /**
     * F245: a time typed by hand — "৩০", "৩০মি", "১ঘ", "১ঘ ৩০মি", "1.5h", "২ ঘণ্টা" — in minutes.
     * A bare number is minutes. Null when nothing (or nothing sensible) was written.
     */
    /** Hour and minute words, Bangla and English (owner, 28 Dec: "20 Minutes", "1h 30m" too). */
    private const HOUR_WORDS = 'ঘণ্টা|ঘন্টা|ঘ|hours|hour|hrs|hr|h';

    private const MINUTE_WORDS = 'মিনিট|মি|minutes|minute|mins|min|m';

    public static function parseMinutes(?string $text): ?int
    {
        $t = trim(strtr((string) $text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));
        $t = preg_replace('/\s+/u', ' ', mb_strtolower($t));
        if ($t === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $t)) {
            $m = (int) $t;
        } elseif (preg_match('/^(\d+):([0-5]\d)$/', $t, $x)) { // 1:30
            $m = (int) $x[1] * 60 + (int) $x[2];
        } else {
            $h = self::HOUR_WORDS;
            $mi = self::MINUTE_WORDS;
            if (! preg_match("/^(?:(\d+(?:\.\d+)?) ?(?:$h)(?![a-z])\.?)? ?(?:(?:and|ও|,)? ?(\d+) ?(?:$mi)(?![a-z])\.?)?$/u", $t, $x) || (($x[1] ?? '') === '' && ($x[2] ?? '') === '')) {
                return null;
            }
            $m = (int) round(((float) ($x[1] ?? 0)) * 60) + (int) ($x[2] ?? 0);
        }

        return $m > 0 && $m <= 60000 ? $m : null;
    }

    /** "কাজ — ১ঘ" → ["কাজ", 60]; a line without a time at its end stays as it is. */
    public static function splitEstimate(string $line): array
    {
        $h = self::HOUR_WORDS;
        $mi = self::MINUTE_WORDS;
        if (preg_match("/^(.*\S)\s*[—–-]\s*([০-৯0-9.]+\s*(?:$h|$mi)(?:\s*[০-৯0-9]+\s*(?:$mi))?)\s*$/iu", $line, $x)
            && ($m = self::parseMinutes($x[2])) !== null) {
            return [$x[1], $m];
        }

        return [$line, null];
    }

    /** "১ঘ ৩০মি" — short, for the task card. */
    public static function short(?int $minutes): string
    {
        if (! $minutes) {
            return '—';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return trim(($h ? Order::banglaDigits($h).'ঘ ' : '').($m ? Order::banglaDigits($m).'মি' : ''));
    }

    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return ($h ? Order::banglaDigits($h).' ঘণ্টা ' : '').Order::banglaDigits($m).' মিনিট';
    }

    public static function clock(Carbon $at): string
    {
        return ContactHours::clock($at->copy()->timezone(DhakaTime::TZ)->format('H:i'));
    }

    private static function tellAdmins(User $from, string $title, string $body, string $tag): void
    {
        User::role(Roles::ADMIN)->pluck('id')->reject(fn ($id) => $id === $from->id)
            ->each(fn ($id) => Push::toUser($id, $title, $body, '/admin/staff-tasks', $tag));
    }
}
