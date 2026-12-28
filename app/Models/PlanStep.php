<?php

namespace App\Models;

use App\Enums\StaffTaskStatus;
use App\Services\Staff\Plans;
use App\Services\Staff\StaffTasks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** F247: a plan's step — what, by when, who; sent on, it becomes that person's team task. */
class PlanStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done_at' => 'datetime', 'estimate_minutes' => 'integer', 'position' => 'integer',
            'weekdays' => 'array', 'every_days' => 'integer', 'every_hours' => 'integer'];
    }

    protected static function booted(): void
    {
        // F250: a repeating step keeps its repeat in step with it
        static::saved(fn (PlanStep $s) => Plans::syncRepeat($s));
    }

    public function repeat(): HasOne
    {
        return $this->hasOne(StaffTaskRepeat::class);
    }

    public function repeats(): bool
    {
        return ($this->repeat_days ?? 'once') !== 'once';
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(StaffTask::class, 'staff_task_id');
    }

    /** Ticked here, or its team task (or the day it was carried to) is done; a repeating one when its last day has passed. */
    public function isDone(): bool
    {
        if ($this->done_at) {
            return true;
        }
        if ($this->repeats()) {
            $end = $this->due_on ?? $this->plan?->ends_on;

            return $end !== null && $end->toDateString() < StaffTasks::today();
        }
        if (! $this->staff_task_id) {
            return false;
        }

        return StaffTasks::latest($this->staff_task_id)?->status === StaffTaskStatus::Done;
    }

    /** F250: "🔁 প্রতিদিন · ১২ দিনের ১০ দিন হয়েছে" for a repeating step. */
    public function repeatLine(): ?string
    {
        if (! $this->repeats()) {
            return null;
        }
        $r = $this->repeat;
        $line = '🔁 '.($r ? $r->rule() : 'বারবার');
        if ($r && ($n = $r->tasks()->count())) {
            $done = $r->tasks()->where('status', StaffTaskStatus::Done->value)->count();
            $unit = $r->times === 'hourly' ? 'বারের' : 'দিনের';
            $line .= ' · '.Order::banglaDigits($n).' '.$unit.' '.Order::banglaDigits($done).' '.($r->times === 'hourly' ? 'বার' : 'দিন').' হয়েছে';
        }

        return $line;
    }

    public function isLate(): bool
    {
        if ($this->repeats()) {
            return false;
        }

        return $this->due_on !== null && ! $this->isDone() && $this->due_on->toDateString() < StaffTasks::today();
    }
}
