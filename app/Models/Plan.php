<?php

namespace App\Models;

use App\Enums\PlanStatus;
use App\Services\Staff\Plans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F247 (owner, 28 Dec): one Dawat plan with its steps. Admins, its lead, its step people and its maker see it. */
class Plan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => PlanStatus::class, 'starts_on' => 'date', 'ends_on' => 'date'];
    }

    protected static function booted(): void
    {
        // F250: the plan's dates and status decide when its repeating steps come
        static::saved(fn (Plan $p) => $p->steps()->get()->each(fn (PlanStep $s) => Plans::syncRepeat($s->setRelation('plan', $p))));
    }

    public function steps(): HasMany
    {
        return $this->hasMany(PlanStep::class)->orderBy('position');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_id');
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user?->isAdmin()) {
            return $query;
        }
        $id = $user?->id ?? 0;

        return $query->where(fn (Builder $w) => $w->where('created_by', $id)->orWhere('lead_id', $id)
            ->orWhereHas('steps', fn (Builder $s) => $s->where('user_id', $id)));
    }

    public function canSee(?User $user): bool
    {
        return $user !== null && static::query()->whereKey($this->id)->visibleTo($user)->exists();
    }

    /** Admins, its maker and its lead change it. */
    public function canEdit(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->created_by === $user->id || $this->lead_id === $user->id);
    }

    /** @return array{done: int, total: int, percent: int} */
    public function progress(): array
    {
        $steps = $this->relationLoaded('steps') ? $this->steps : $this->steps()->with('task')->get();
        $done = $steps->filter->isDone()->count();
        $total = $steps->count();

        return ['done' => $done, 'total' => $total, 'percent' => $total ? (int) round($done * 100 / $total) : 0];
    }
}
