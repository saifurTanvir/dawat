<?php

namespace App\Services\Staff;

use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\MeetingAction;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\BnDate;

/** F246 (owner, 28 Dec): meetings — reminders, the minutes going out, to-dos becoming team tasks. */
final class Meetings
{
    public static function url(Meeting $m): string
    {
        return '/admin/meetings/'.$m->id;
    }

    /**
     * Each to-do with a person and not yet sent becomes that person's task today, with its estimate
     * and due date (F245). They get a push from the task list.
     *
     * @return int how many were sent
     */
    public static function sendActions(Meeting $m, ?User $by): int
    {
        $n = 0;
        $m->actions()->whereNull('staff_task_id')->whereNotNull('user_id')->with('user')->get()
            ->each(function (MeetingAction $a) use ($m, $by, &$n) {
                if (! $a->user) {
                    return;
                }
                $task = StaffTasks::assign($a->user, StaffTasks::today(), $a->title, $by, 'মিটিং: '.$m->title.' ('.BnDate::day($m->starts_at).')',
                    $a->estimate_minutes, $a->due_on?->toDateString())->first();
                if ($task) {
                    $a->forceFill(['staff_task_id' => $task->id])->save();
                    $n++;
                }
            });

        return $n;
    }

    /** "মিনিটস এসেছে" to everyone in it but the one who wrote it — once. */
    public static function sendMinutes(Meeting $m, ?User $by): int
    {
        $people = $m->attendees()->get()->reject(fn (User $u) => $u->id === $by?->id);
        foreach ($people as $u) {
            Push::toUser($u, 'মিটিংয়ের মিনিটস: '.$m->title, 'সিদ্ধান্ত আর করণীয় দেখুন।', self::url($m), 'meeting-'.$m->id);
        }
        $m->forceFill(['minutes_sent_at' => now()])->save();

        return $people->count();
    }

    /** About half an hour before, everyone in a coming meeting hears of it — once. */
    public static function remind(): int
    {
        $n = 0;
        Meeting::where('status', MeetingStatus::Planned->value)->whereNull('reminded_at')
            ->whereBetween('starts_at', [now(), now()->addMinutes(35)])->with('attendees')->get()
            ->each(function (Meeting $m) use (&$n) {
                foreach ($m->attendees as $u) {
                    Push::toUser($u, 'মিটিং '.BnDate::dayTime($m->starts_at).'-এ', $m->title.($m->place ? ' · '.$m->place : ''), self::url($m), 'meeting-'.$m->id);
                    $n++;
                }
                $m->forceFill(['reminded_at' => now()])->save();
            });

        return $n;
    }

    /** "৩টা করণীয় · ১টা কাজ শেষ" */
    public static function actionsLine(Meeting $m): ?string
    {
        $all = $m->actions;
        if ($all->isEmpty()) {
            return null;
        }
        $sent = $all->whereNotNull('staff_task_id');
        $done = $sent->filter(fn (MeetingAction $a) => StaffTasks::latest($a->staff_task_id)?->status?->value === 'done')->count(); // a carried task counts where it is now

        return Order::banglaDigits($all->count()).'টা করণীয়'.($sent->count() ? ' · '.Order::banglaDigits($done).'/'.Order::banglaDigits($sent->count()).' কাজ শেষ' : '');
    }
}
