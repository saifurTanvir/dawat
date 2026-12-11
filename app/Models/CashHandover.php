<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F186: one hand-over of cash — rider → Operation Head (to_user), or → Dawat (to_user null). */
class CashHandover extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'rejected_at' => 'datetime'];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'handover_id');
    }

    public function isOpen(): bool
    {
        return $this->confirmed_at === null && $this->rejected_at === null;
    }
}
