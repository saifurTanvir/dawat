<?php

namespace App\Services\Staff;

use App\Models\Plan;
use App\Models\PlanStep;
use App\Models\User;
use App\Support\BnDate;

/** F247 (owner, 28 Dec): a plan's steps going to the team's task lists. */
final class Plans
{
    /**
     * Each step with a person, not done and not yet sent, becomes that person's task today, with its
     * estimate and date (F245).
     *
     * @return int how many were sent
     */
    public static function sendSteps(Plan $plan, ?User $by): int
    {
        $n = 0;
        $plan->steps()->whereNull('staff_task_id')->whereNull('done_at')->whereNotNull('user_id')->with('user')->get()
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
