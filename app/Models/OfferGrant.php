<?php

namespace App\Models;

use App\Support\BnDate;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F213: an offer for a customer or a cook on a run of days. */
#[Fillable(['offer_id', 'customer_id', 'kitchen_id', 'from_date', 'to_date', 'created_by'])]
class OfferGrant extends Model
{
    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function scopeRunningOn(Builder $q, string $date): Builder
    {
        return $q->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date)
            ->whereHas('offer', fn ($o) => $o->where('active', true));
    }

    /** "প্রথম সপ্তাহ · ১৮ ডিসেম্বর – ২৪ ডিসেম্বর" */
    public function text(): string
    {
        return ($this->offer?->name ?? 'অফার').' · '.BnDate::day($this->from_date->toDateString()).' – '.BnDate::day($this->to_date->toDateString());
    }
}
