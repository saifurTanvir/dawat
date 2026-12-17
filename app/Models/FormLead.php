<?php

namespace App\Models;

use App\Enums\CustomerStatus;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * F198: the area from the lead's answer, matched to an area customers can be in.
     * "মধ্য বাড্ডা, অফিস" or "Badda" both find বাড্ডা; nothing found leaves it to the person.
     */
    public function guessAreaId(): ?int
    {
        $said = mb_strtolower(trim((string) $this->area));
        if ($said === '') {
            return null;
        }
        $best = null;
        $wider = [];
        foreach (Area::whereIn('id', array_keys(Area::customerOptions()))->get(['id', 'name', 'slug']) as $area) {
            foreach (array_filter([mb_strtolower($area->name), str_replace('-', ' ', (string) $area->slug)]) as $n) {
                if (mb_strlen($n) < 3) {
                    continue;
                }
                if (str_contains($said, $n)) {
                    // The answer names this area: the longest such name wins ("মধ্য বাড্ডা" over "বাড্ডা").
                    if (! $best || mb_strlen($n) > $best[1]) {
                        $best = [$area->id, mb_strlen($n)];
                    }
                } elseif (str_contains($n, $said)) {
                    $wider[$area->id] = true; // "বাড্ডা" said, "উত্তর বাড্ডা" here
                }
            }
        }

        // A broad answer that fits several areas is left to the person.
        return $best[0] ?? (count($wider) === 1 ? array_key_first($wider) : null);
    }

    /** F198: the office from the lead's answer, matched to an active office by name. */
    public function guessCompanyId(): ?int
    {
        $said = mb_strtolower(trim((string) $this->office));
        if (mb_strlen($said) < 3) {
            return null;
        }
        foreach (Company::where('is_active', true)->get(['id', 'name']) as $company) {
            $n = mb_strtolower(trim($company->name));
            if (mb_strlen($n) >= 3 && (str_contains($said, $n) || str_contains($n, $said))) {
                return $company->id;
            }
        }

        return null;
    }

    /** F198: what the call found out, carried to the customer's "খাবার নিয়ে". */
    public function customerNote(): ?string
    {
        $bits = array_filter([
            $this->start_when ? 'শুরু: '.$this->start_when : null,
            $this->people ? 'কতজন: '.$this->people : null,
            $this->note,
        ]);

        return $bits ? mb_substr(implode(' · ', $bits), 0, 300) : null;
    }

    /**
     * F203 (owner, 17 Dec): the lead is already a customer — marked so, or their number has a
     * running customer however they joined (app, call list, admin). Stopped customers don't count.
     */
    public function scopeBecameCustomer(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('status', 'customer')
            // NULL-safe both sides, so "not a customer" keeps leads without a number.
            ->orWhere(fn (Builder $p) => $p->whereNotNull('phone')->whereIn('phone', User::query()->select('phone')->whereNotNull('phone')
                ->whereHas('customer', fn (Builder $c) => $c->where('status', '!=', CustomerStatus::Stopped)))));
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
