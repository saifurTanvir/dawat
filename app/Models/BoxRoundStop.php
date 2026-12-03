<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BoxRoundStop extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(BoxRound::class, 'box_round_id');
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }
}
