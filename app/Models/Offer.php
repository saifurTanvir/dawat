<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F211: an offer an admin puts on a meal (see the offers migration). */
#[Fillable(['name', 'food_pct', 'delivery_pct', 'cap_plate_paisa', 'cook_fee_pct', 'active', 'note', 'created_by'])]
class Offer extends Model
{
    protected function casts(): array
    {
        return ['food_pct' => 'integer', 'delivery_pct' => 'integer', 'cap_plate_paisa' => 'integer', 'cook_fee_pct' => 'integer', 'active' => 'boolean'];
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
            $this->cap_plate_paisa ? 'প্লেট সর্বোচ্চ ৳'.Order::banglaDigits((string) intdiv($this->cap_plate_paisa, 100)) : null,
        ]);
        $parts = array_filter([
            $customer ? 'গ্রাহক: '.implode(', ', $customer) : null,
            $this->cook_fee_pct ? 'গৃহিণী: '.($this->cook_fee_pct >= 100 ? 'দাওয়াতের ফি লাগবে না' : 'দাওয়াতের ফিতে '.$pct($this->cook_fee_pct).' ছাড়') : null,
        ]);

        return $parts ? implode(' · ', $parts) : 'কোনো ছাড় নেই';
    }

    /** Whether it lets the customer off anything. */
    public function forCustomer(): bool
    {
        return $this->food_pct > 0 || $this->delivery_pct > 0 || $this->cap_plate_paisa > 0;
    }

    /**
     * What it lets a box off (one plate unless told), in whole taka: the % off food and delivery, or — with a
     * price cap — whatever the plate (food + delivery + box) costs above the cap; the bigger
     * of the two. Never more than food + delivery.
     */
    public function offPerPlate(int $foodPaisa, int $deliveryPaisa, int $boxPaisa, int $plates = 1, int $otherPaisa = 0): int
    {
        $deliveryPaisa = max(0, $deliveryPaisa);
        $pct = (int) round(($foodPaisa * $this->food_pct / 100 + $deliveryPaisa * $this->delivery_pct / 100) / 100) * 100;
        $over = $foodPaisa + $deliveryPaisa + $boxPaisa + $otherPaisa - $this->cap_plate_paisa * max(1, $plates);
        $cap = $this->cap_plate_paisa ? (int) ceil(max(0, $over) / 100) * 100 : 0;

        return min($foodPaisa + $deliveryPaisa, max($pct, $cap));
    }
}
