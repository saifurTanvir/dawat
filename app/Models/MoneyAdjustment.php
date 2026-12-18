<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F222: money still to square after a box changed (see the money_adjustments migration). */
class MoneyAdjustment extends Model
{
    protected $guarded = ['id'];

    public const PARTIES = ['kitchen' => 'গৃহিণী', 'rider' => 'রাইডার', 'customer' => 'গ্রাহক'];

    protected function casts(): array
    {
        return ['amount_paisa' => 'integer', 'settled_at' => 'datetime', 'proof' => 'array'];
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('settled_at');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** The cook, rider or customer it is with. */
    public function partyName(): string
    {
        return match ($this->party) {
            'kitchen' => Kitchen::find($this->party_id)?->display_name ?? '—',
            'rider' => User::find($this->party_id)?->name ?? '—',
            default => Customer::find($this->party_id)?->user?->name ?? '—',
        };
    }
}
