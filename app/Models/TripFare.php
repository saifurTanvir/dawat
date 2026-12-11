<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F179: one delivery trip's fare, worked out when its boxes were handed over. */
class TripFare extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }

    public function drop(): BelongsTo
    {
        return $this->belongsTo(OfficeDrop::class, 'office_drop_id');
    }

    public function shahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shahidar_id');
    }
}
