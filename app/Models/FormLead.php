<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F195: one person who filled a Meta lead-form ad. */
class FormLead extends Model
{
    /** status => [label, colour, still to work on] */
    public const STATUSES = [
        'new' => ['নতুন — ফোন করুন', 'danger', true],
        'no_answer' => ['ফোন ধরেননি', 'warning', true],
        'called' => ['কথা হয়েছে', 'info', true],
        'interested' => ['আগ্রহী', 'warning', true],
        'agreed' => ['রাজি', 'success', true],
        'customer' => ['গ্রাহক হয়েছেন', 'success', false],
        'not_interested' => ['রাজি নন', 'gray', false],
        'outside' => ['এলাকার বাইরে', 'gray', false],
    ];

    /** The ad's areas (owner, 15 Dec). An answer outside these gets a mark; the lead is still called. */
    public const AREAS = ['বাড্ডা', 'শাহজাদপুর', 'গুলশান', 'বনানী', 'নিকেতন', 'বারিধারা', 'বসুন্ধরা', 'আফতাবনগর', 'বনশ্রী',
        'badda', 'shahjadpur', 'shahzadpur', 'gulshan', 'banani', 'niketan', 'baridhara', 'bashundhara', 'aftabnagar', 'banasree', 'banashree'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'lead_at' => 'datetime',
            'called_at' => 'datetime',
            'follow_up_on' => 'date',
            'outside' => 'boolean',
            'is_test' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** @return list<string> */
    public static function openStatuses(): array
    {
        return array_keys(array_filter(self::STATUSES, fn ($s) => $s[2]));
    }

    public static function isInside(?string $area): bool
    {
        if (blank($area)) {
            return true; // no answer: let the call decide
        }
        $a = mb_strtolower($area);

        return collect(self::AREAS)->contains(fn ($x) => str_contains($a, mb_strtolower($x)));
    }
}
