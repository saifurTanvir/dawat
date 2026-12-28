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

    /** F251: the ticket's first day — a carried task is one ticket with one number and one thread. */
    public function root(): StaffTask
    {
        $t = $this;
        for ($i = 0; $t->carried_from_id && $i < 400; $i++) {
            $prev = static::find($t->carried_from_id);
            if (! $prev) {
                break;
            }
            $t = $prev;
        }

        return $t;
    }

    /** F251: "T-123" — the number to copy and ask about. */
    public function key(): string
    {
        return 'T-'.$this->root()->id;
    }

    public function comments(): HasMany
    {
        return $this->hasMany(StaffTaskComment::class, 'staff_task_id')->oldest();
    }

    /** F251: the person, whoever gave it, and admins. */
    public function canSeeTicket(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        $root = $this->root();

        return static::where(fn ($q) => $q->whereKey($root->id)->orWhere('id', $this->id))
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('assigned_by', $user->id))->exists()
            || ($this->user_id === $user->id || $this->assigned_by === $user->id);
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
