<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * F175: one thing a cook can put on a plate in the calculator — its main
 * ingredient and how much of it, oil, and the rest (masala, onion…) as taka.
 */
#[Fillable(['section', 'group', 'name', 'meal_ingredient_id', 'quantity', 'yield_percent', 'oil_ml', 'other_paisa', 'sort_order', 'is_active'])]
class MealDish extends Model
{
    /** Owner (22 Dec): the cooks' price list follows market prices and dishes. */
    protected static function booted(): void
    {
        static::saved(fn () => PriceGuide::refreshPrices());
        static::deleted(fn () => PriceGuide::refreshPrices());
    }

    public const SECTIONS = [
        'rice' => 'ভাত',
        'main' => 'মূল তরকারি',
        'side' => 'সবজি ও ভাজি',
        'bhorta' => 'ভর্তা',
        'dal' => 'ডাল',
        'extra' => 'অন্যান্য',
    ];

    public const GROUPS = ['মুরগি', 'মাছ', 'মাংস', 'ডিম', 'নিরামিষ'];

    protected function casts(): array
    {
        return [
            'quantity' => 'float', 'yield_percent' => 'integer', 'oil_ml' => 'integer',
            'other_paisa' => 'integer', 'sort_order' => 'integer', 'is_active' => 'boolean',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(MealIngredient::class, 'meal_ingredient_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    /** One serving's cost in paisa, cooked in this oil. */
    public function costPaisa(?MealIngredient $oil): float
    {
        $main = $this->ingredient ? $this->ingredient->costOf($this->quantity) * 100 / max(1, $this->yield_percent) : 0.0;
        $oilCost = $oil && $this->oil_ml > 0 ? $oil->costOf($this->oil_ml) : 0.0;

        return $main + $oilCost + $this->other_paisa;
    }
}
