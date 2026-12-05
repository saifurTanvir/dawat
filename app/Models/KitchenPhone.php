<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F151: another number of a cook's — for the team and her area manager, never for buyers. */
class KitchenPhone extends Model
{
    public const MAX = 4;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['whatsapp' => 'boolean', 'calls' => 'boolean'];
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    /** "০১৭… (ছেলের নম্বর) · WhatsApp, কল" */
    public function line(): string
    {
        $how = array_filter([$this->whatsapp ? 'WhatsApp' : null, $this->calls ? 'কল' : null]);

        return $this->phone.($this->note ? ' ('.$this->note.')' : '').($how ? ' · '.implode(', ', $how) : '');
    }
}
