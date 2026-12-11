<?php

namespace App\Models;

use App\Casts\AsGeoPoint;
use App\Services\Regular\OfficeDrops;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** F68: an office whose employees eat Dawat's lunch as regular customers. */
class Company extends Model
{
    protected $guarded = ['id'];

    /** F95: the office pin is for admins and its area manager's round only. */
    protected $hidden = ['location'];

    protected static function booted(): void
    {
        // Owner, 8 Dec: an office switched on or off regroups its employees' boxes still to go.
        static::updated(function (Company $company) {
            if ($company->wasChanged('is_active')) {
                Customer::where('company_id', $company->id)->get()
                    ->each(fn (Customer $c) => app(OfficeDrops::class)->rehome($c));
            }
        });
    }

    /** F182: how the office takes its trips (agreed on the phone; the default needs nothing). */
    public const RECEIVE_MODES = [
        'office_free' => 'অফিসের কেউ নেবেন — টাকা লাগবে না',
        'office_paid' => 'অফিসের কেউ নেবেন — দাওয়াত তাঁকে টাকা দেবে',
        'team_discount' => 'দলের একজন নেবেন — তিনি ছাড় পাবেন',
        'team_free' => 'দলের একজন নেবেন — ছাড় ছাড়া',
    ];

    public function receivesByTeam(): bool
    {
        return in_array($this->receive_mode, ['team_discount', 'team_free'], true);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'location' => AsGeoPoint::class];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** The office's person who takes the drop and gets its code. */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function drops(): HasMany
    {
        return $this->hasMany(OfficeDrop::class);
    }
}
