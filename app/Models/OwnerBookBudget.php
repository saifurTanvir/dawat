<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F267: how much the owner plans to spend on one category in one month. */
class OwnerBookBudget extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['month' => 'date', 'amount_paisa' => 'integer'];
    }
}
