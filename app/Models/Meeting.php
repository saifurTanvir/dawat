<?php

namespace App\Models;

use App\Enums\MeetingKind;
use App\Enums\MeetingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F246 (owner, 28 Dec): one Dawat meeting. Only its people (and admins) see it. */
class Meeting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => MeetingKind::class,
            'status' => MeetingStatus::class,
            'starts_at' => 'datetime',
            'decisions' => 'array',
            'files' => 'array',
            'reminded_at' => 'datetime',
            'minutes_sent_at' => 'datetime',
        ];
    }

    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(MeetingAction::class)->orderBy('position');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** What this person may see: admins all; anyone else the meetings they are in (or made). */
    public function scopeVisibleTo(Builder $q, ?User $user): Builder
    {
        if ($user?->isAdmin()) {
            return $q;
        }

        return $q->where(fn (Builder $w) => $w->where('created_by', $user?->id ?? 0)
            ->orWhereHas('attendees', fn (Builder $a) => $a->whereKey($user?->id ?? 0)));
    }

    public function canSee(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->created_by === $user->id || $this->attendees()->whereKey($user->id)->exists());
    }

    /** Admins and whoever made it change it; the others read it. */
    public function canEdit(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->created_by === $user->id);
    }
}
