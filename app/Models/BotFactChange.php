<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F183: a staff change to a bot fact, waiting for an admin. */
#[Fillable(['bot_fact_id', 'action', 'data', 'before', 'requested_by', 'status', 'reviewed_by', 'reviewed_at', 'review_note'])]
class BotFactChange extends Model
{
    public const ACTIONS = ['create' => 'নতুন তথ্য', 'update' => 'বদল'];

    public const STATUSES = ['pending' => 'অনুমোদন বাকি', 'approved' => 'অনুমোদিত', 'rejected' => 'বাতিল'];

    protected function casts(): array
    {
        return ['data' => 'array', 'before' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function fact(): BelongsTo
    {
        return $this->belongsTo(BotFact::class, 'bot_fact_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
