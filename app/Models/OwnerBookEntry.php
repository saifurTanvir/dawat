<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F267: one line of the owner's own income-expense book (App\Support\OwnerBooks). */
class OwnerBookEntry extends Model
{
    public const TYPES = ['expense' => 'খরচ', 'income' => 'আয়'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['on' => 'date', 'amount_paisa' => 'integer'];
    }
}
