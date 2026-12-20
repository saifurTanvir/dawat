<?php

namespace App\Models;

use App\Services\Admin\DashboardData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Owner (20 Dec): a pair with another cook for a few days (App\Services\Regular\TempCook). */
class PairingTemp extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'move_today' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', ['planned', 'active']);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    public function shahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shahidar_id');
    }

    public function backKitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class, 'back_kitchen_id');
    }

    public function backShahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'back_shahidar_id');
    }

    /** "২১ ডিসে – ২৩ ডিসে" */
    public function span(): string
    {
        $d = fn ($date) => Order::banglaDigits($date->format('j')).' '.DashboardData::monthName($date);

        return $this->starts_on->equalTo($this->ends_on) ? $d($this->starts_on) : $d($this->starts_on).' – '.$d($this->ends_on);
    }

    /** One line for lists: what is going on with this pair. */
    public function line(): string
    {
        return $this->status === 'active'
            ? 'অস্থায়ী · '.$this->span().' — পরে আবার '.($this->backKitchen?->display_name ?? 'আগের গৃহিণী')
            : $this->span().' অস্থায়ী: '.$this->kitchen?->display_name;
    }
}
