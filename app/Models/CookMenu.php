<?php

namespace App\Models;

use App\Enums\MealSlot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * F162: what a cook will cook on a day for one meal, sent the evening before (or set
 * from her last price at the deadline, `auto`) and posted on the morning itself.
 * `images` holds stored photos (FoodPhotoProcessor::store() rows) until the post takes them.
 */
class CookMenu extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'meal_slot' => MealSlot::class,
            'images' => 'array',
            'auto' => 'boolean',
            'customers_told_at' => 'datetime',
        ];
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public static function for(Kitchen|int $kitchen, string $date, MealSlot $slot): ?self
    {
        return self::where('kitchen_id', is_int($kitchen) ? $kitchen : $kitchen->id)
            ->whereDate('date', $date)->where('meal_slot', $slot->value)->first();
    }
}
