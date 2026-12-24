<?php

namespace App\Models;

use App\Enums\MealSlot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F188: something Customer Experience calls about and closes. */
class CxIssue extends Model
{
    protected $guarded = ['id'];

    public const KINDS = [
        'skip' => ['গ্রাহক খাবেন না', 'gray'],
        'change' => ['অন্য খাবার চান', 'warning'],
        'pick' => ['অন্য গৃহিণীর খাবার নিলেন', 'gray'],
        'cook_off' => ['গৃহিণী খাবার দেবেন না', 'danger'],
        'low_review' => ['খাবার পছন্দ হয়নি', 'danger'],
        'guest' => ['অতিথির খাবার', 'info'],
        'bill_due' => ['বিলের টাকা বাকি', 'warning'], // F219
        'temp_cook' => ['অস্থায়ী গৃহিণী', 'warning'], // F230
        'account_delete' => ['অ্যাকাউন্ট মোছার অনুরোধ', 'danger'], // owner, 24 Dec: store apps
        'price' => ['দাম সীমার বেশি — খাবার আটকে', 'danger'], // F225: dealt with first
    ];

    protected function casts(): array
    {
        return ['service_date' => 'date', 'meal_slot' => MealSlot::class, 'handled_at' => 'datetime', 'alerted_at' => 'datetime'];
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind][0] ?? $this->kind;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
