<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F221: a closed account (see the money_closes migration). */
class MoneyClose extends Model
{
    protected $guarded = ['id'];

    public const KINDS = ['day' => 'দৈনিক', 'week' => 'সাপ্তাহিক', 'month' => 'মাসিক'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'totals' => 'array', 'mismatches' => 'array'];
    }
}
