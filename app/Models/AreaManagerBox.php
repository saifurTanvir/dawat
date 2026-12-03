<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Owner, 3 Dec: boxes Dawat gave an area manager (the admin enters them). */
class AreaManagerBox extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['given_at' => 'datetime', 'boxes' => 'integer'];
    }

    public function shahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shahidar_id');
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by');
    }
}
