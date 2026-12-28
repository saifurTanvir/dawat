<?php

namespace App\Models;

use App\Enums\StaffTaskStatus;
use App\Services\Staff\StaffTasks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** Owner (24 Dec): one task for one team member on one day. A task not finished comes again the next day (carried_from_id). */
class StaffTask extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'first_day' => 'date',
            'status' => StaffTaskStatus::class,
            'progress' => 'integer',
            'position' => 'integer',
            'carried_at' => 'datetime',
            'status_at' => 'datetime',
            'estimate_minutes' => 'integer',
            'spent_minutes' => 'integer',
            'due_on' => 'date',
            'ongoing' => 'boolean',
            'repeat_slot' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(StaffTaskUpdate::class)->latest('id');
    }

    /** F248: the repeat it came from. */
    public function repeat(): BelongsTo
    {
        return $this->belongsTo(StaffTaskRepeat::class, 'repeat_id');
    }

    /** F245: past its due date and not finished. */
    public function isOverdue(): bool
    {
        return $this->due_on !== null && $this->status->isOpen() && $this->due_on->toDateString() < StaffTasks::today();
    }

    /** F245: took longer than the estimate. */
    public function isOverEstimate(): bool
    {
        return $this->estimate_minutes && $this->spent_minutes && $this->spent_minutes > $this->estimate_minutes;
    }

    public function isCarried(): bool
    {
        return $this->carried_from_id !== null;
    }

    /** How many days it has been on the list before this one. */
    public function daysLate(): int
    {
        return (int) Carbon::parse($this->first_day)->diffInDays(Carbon::parse($this->day));
    }
}
