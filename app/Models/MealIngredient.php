<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F175: one market price the meal calculator uses (per kg, litre, dozen or piece). */
#[Fillable(['name', 'unit', 'price_paisa', 'kind', 'sort_order', 'is_active'])]
class MealIngredient extends Model
{
    /** Owner (22 Dec): the cooks' price list follows market prices and dishes. */
    protected static function booted(): void
    {
        static::saved(fn () => PriceGuide::refreshPrices());
        static::deleted(fn () => PriceGuide::refreshPrices());
    }

    public const UNITS = ['kg' => 'কেজি', 'litre' => 'লিটার', 'dozen' => 'ডজন', 'piece' => 'পিস'];

    public const KINDS = ['rice' => 'চাল', 'oil' => 'তেল', 'other' => 'অন্যান্য'];

    protected function casts(): array
    {
        return ['price_paisa' => 'integer', 'sort_order' => 'integer', 'is_active' => 'boolean'];
    }

    public function dishes(): HasMany
    {
        return $this->hasMany(MealDish::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    /** What the quantity of a dish is counted in: grams, ml or pieces. */
    public function quantityUnit(): string
    {
        return match ($this->unit) {
            'kg' => 'গ্রাম',
            'litre' => 'মিলি',
            default => 'পিস',
        };
    }

    /** Cost of $quantity (grams/ml for kg/litre, pieces otherwise), in paisa. */
    public function costOf(float $quantity): float
    {
        return match ($this->unit) {
            'kg', 'litre' => $this->price_paisa * $quantity / 1000,
            'dozen' => $this->price_paisa * $quantity / 12,
            default => $this->price_paisa * $quantity,
        };
    }
}
