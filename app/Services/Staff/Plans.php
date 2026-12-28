<?php

namespace App\Services\Staff;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanStep;
use App\Models\StaffTaskRepeat;
use App\Models\User;
use App\Support\BnDate;

/** F247 (owner, 28 Dec): a plan's steps going to the team's task lists. */
final class Plans
{
    /**
     * F250: a repeating step's repeat — made, changed or switched off to match the step and its plan.
     * It runs while the plan is "চলছে", the step is not ticked done and has a person, from the plan's
     * start (or today) until the step's date (or the plan's end).
     */
    public static function syncRepeat(PlanStep $s): void
    {
        $repeat = StaffTaskRepeat::where('plan_step_id', $s->id)->first();
        if (! $s->repeats()) {
            $repeat?->update(['active' => false]);

            return;
        }
        $plan = $s->plan ?? $s->plan()->first();
        if (! $plan) {
            return;
        }
        $hourly = $s->times === 'hourly';
        $data = [
            'user_id' => $s->user_id ?? $plan->lead_id ?? $plan->created_by,
            'title' => $s->title, 'details' => 'পরিকল্পনা: '.$plan->title, 'estimate_minutes' => $s->estimate_minutes,
            'days' => $s->repeat_days, 'weekdays' => $s->repeat_days === 'weekdays' ? $s->weekdays : null,
            'every_days' => $s->repeat_days === 'every' ? $s->every_days : null,
            'times' => $hourly ? 'hourly' : 'once', 'at' => $hourly ? null : ($s->at ?? '10:00'),
            'from' => $hourly ? $s->from : null, 'until' => $hourly ? $s->until : null, 'every_hours' => $hourly ? $s->every_hours : null,
            'starts_on' => $plan->starts_on?->toDateString() ?? StaffTasks::today(),
            'ends_on' => ($s->due_on ?? $plan->ends_on)?->toDateString(),
            'active' => $plan->status === PlanStatus::Active && ! $s->done_at && ($s->user_id || $plan->lead_id),
            'created_by' => $plan->created_by,
        ];
        if (! $data['user_id']) {
            $repeat?->update(['active' => false]);

            return;
        }
        $repeat ? $repeat->update($data) : StaffTaskRepeat::create($data + ['plan_step_id' => $s->id]);
    }

    /**
     * Each step with a person, not done and not yet sent, becomes that person's task today, with its
     * estimate and date (F245).
     *
     * @return int how many were sent
     */
    public static function sendSteps(Plan $plan, ?User $by): int
    {
        $n = 0;
        $plan->steps()->whereNull('staff_task_id')->whereNull('done_at')->whereNotNull('user_id')->where('repeat_days', 'once')->with('user')->get() // F250: repeating ones come by themselves
            ->each(function (PlanStep $s) use ($plan, $by, &$n) {
                if (! $s->user) {
                    return;
                }
                $task = StaffTasks::assign($s->user, StaffTasks::today(), $s->title, $by,
                    'পরিকল্পনা: '.$plan->title.($s->due_on ? ' · এই ধাপ '.BnDate::day($s->due_on).'-এর মধ্যে' : ''),
                    $s->estimate_minutes, $s->due_on?->toDateString())->first();
                if ($task) {
                    $s->forceFill(['staff_task_id' => $task->id])->save();
                    $n++;
                }
            });

        return $n;
    }
}
