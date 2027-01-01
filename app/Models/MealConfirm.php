<?php

namespace App\Models;

use App\Enums\MealSlot;
use Illuminate\Database\Eloquent\Model;

/** F266: a customer said yes to a day's meal ("নেব") — needed where the rule is "না জানালে খাবার যাবে না". */
class MealConfirm extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['service_date' => 'date:Y-m-d', 'meal_slot' => MealSlot::class];
    }
}
