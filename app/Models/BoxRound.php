<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Owner, 3 Dec: one trip taking empty boxes round the cooks. */
class BoxRound extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'start_lat' => 'float', 'start_lng' => 'float'];
    }

    public function stops(): HasMany
    {
        return $this->hasMany(BoxRoundStop::class)->orderBy('position');
    }
}
