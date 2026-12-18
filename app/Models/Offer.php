<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F211: an offer an admin puts on a meal (see the offers migration). */
#[Fillable(['name', 'food_pct', 'delivery_pct', 'cook_fee_pct', 'active', 'note', 'created_by'])]
class Offer extends Model
{
    protected function casts(): array
    {
        return ['food_pct' => 'integer', 'delivery_pct' => 'integer', 'cook_fee_pct' => 'integer', 'active' => 'boolean'];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** "গ্রাহক: খাবারে ৫০% ছাড়, ডেলিভারি ফ্রি · গৃহিণী: দাওয়াতের ফি লাগবে না" */
    public function summary(): string
    {
        $pct = fn (int $p) => Order::banglaDigits((string) $p).'%';
        $customer = array_filter([
            $this->food_pct ? 'খাবারে '.($this->food_pct >= 100 ? 'পুরো ফ্রি' : $pct($this->food_pct).' ছাড়') : null,
            $this->delivery_pct ? ($this->delivery_pct >= 100 ? 'ডেলিভারি ফ্রি' : 'ডেলিভারিতে '.$pct($this->delivery_pct).' ছাড়') : null,
        ]);
        $parts = array_filter([
            $customer ? 'গ্রাহক: '.implode(', ', $customer) : null,
            $this->cook_fee_pct ? 'গৃহিণী: '.($this->cook_fee_pct >= 100 ? 'দাওয়াতের ফি লাগবে না' : 'দাওয়াতের ফিতে '.$pct($this->cook_fee_pct).' ছাড়') : null,
        ]);

        return $parts ? implode(' · ', $parts) : 'কোনো ছাড় নেই';
    }
}
