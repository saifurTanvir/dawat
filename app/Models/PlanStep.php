<?php

namespace App\Models;

use App\Enums\StaffTaskStatus;
use App\Services\Staff\StaffTasks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F247: a plan's step — what, by when, who; sent on, it becomes that person's team task. */
class PlanStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done_at' => 'datetime', 'estimate_minutes' => 'integer', 'position' => 'integer'];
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

    /** Ticked here, or its team task (or the day it was carried to) is done. */
    public function isDone(): bool
    {
        if ($this->done_at) {
            return true;
        }
        if (! $this->staff_task_id) {
            return false;
        }

        return StaffTasks::latest($this->staff_task_id)?->status === StaffTaskStatus::Done;
    }

    public function isLate(): bool
    {
        return $this->due_on !== null && ! $this->isDone() && $this->due_on->toDateString() < StaffTasks::today();
    }
}
