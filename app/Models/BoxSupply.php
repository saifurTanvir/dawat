<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Owner, 3 Dec: empty one-time boxes an area manager left with a cook. */
class BoxSupply extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['given_at' => 'datetime', 'boxes' => 'integer'];
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    public function shahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shahidar_id');
    }
}
