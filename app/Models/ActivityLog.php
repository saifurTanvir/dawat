<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F201: one line of the activity log. */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    public const EVENTS = [
        'login' => ['ঢুকেছেন', 'success'],
        'login_failed' => ['ঢুকতে ব্যর্থ', 'danger'],
        'logout' => ['বেরিয়েছেন', 'gray'],
        'page' => ['পাতা খুলেছেন', 'info'],
        'created' => ['তৈরি করেছেন', 'success'],
        'updated' => ['বদলেছেন', 'warning'],
        'deleted' => ['মুছেছেন', 'danger'],
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
