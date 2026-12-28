<?php

namespace App\Models;

use App\Services\Staff\StaffTasks;
use App\Support\DhakaTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * F248 (owner, 28 Dec): a team task that comes back by itself — which days (every day, chosen
 * weekdays, or every few days) and when (once at a time, or every few hours between two times).
 */
class StaffTaskRepeat extends Model
{
    protected $guarded = [];

    protected $attributes = ['active' => true, 'days' => 'daily', 'times' => 'once'];

    public const WEEKDAYS = ['6' => 'শনি', '0' => 'রবি', '1' => 'সোম', '2' => 'মঙ্গল', '3' => 'বুধ', '4' => 'বৃহস্পতি', '5' => 'শুক্র'];

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'starts_on' => 'date', 'ends_on' => 'date', 'active' => 'boolean',
            'estimate_minutes' => 'integer', 'every_days' => 'integer', 'every_hours' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function planStep(): BelongsTo
    {
        return $this->belongsTo(PlanStep::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(StaffTask::class, 'repeat_id');
    }

    /** Does it come on this (Dhaka) day? */
    public function onDay(string $day): bool
    {
        if (! $this->active || $day < $this->starts_on->toDateString() || ($this->ends_on && $day > $this->ends_on->toDateString())) {
            return false;
        }
        $d = Carbon::parse($day, DhakaTime::TZ);

        return match ($this->days) {
            'weekdays' => in_array((string) $d->dayOfWeek, array_map('strval', $this->weekdays ?? []), true),
            'every' => (int) Carbon::parse($this->starts_on->toDateString(), DhakaTime::TZ)->diffInDays($d) % max(1, (int) $this->every_days) === 0,
            default => true,
        };
    }

    /** @return list<Carbon> the times it comes on that day, in Dhaka time */
    public function slots(string $day): array
    {
        if (! $this->onDay($day)) {
            return [];
        }
        $at = fn (?string $t) => $t ? Carbon::parse($day.' '.substr($t, 0, 5), DhakaTime::TZ) : null;
        if ($this->times !== 'hourly') {
            return array_values(array_filter([$at($this->at ?? '09:00')]));
        }
        $from = $at($this->from ?? '09:00');
        $until = $at($this->until ?? '18:00');
        $step = max(1, (int) $this->every_hours);
        $out = [];
        for ($t = $from->copy(); $t->lte($until) && count($out) < 24; $t->addHours($step)) {
            $out[] = $t->copy();
        }

        return $out;
    }

    /** "রবি–বৃহস্পতি · সকাল ১০টা" — a short line for the list. */
    public function rule(): string
    {
        $days = match ($this->days) {
            'weekdays' => collect(self::WEEKDAYS)->only(array_map('strval', $this->weekdays ?? []))->implode(', ') ?: '—',
            'every' => 'প্রতি '.Order::banglaDigits((int) $this->every_days).' দিন পরপর',
            default => 'প্রতিদিন',
        };
        $clock = fn (?string $t) => $t ? StaffTasks::clock(Carbon::parse('2000-01-01 '.substr($t, 0, 5), DhakaTime::TZ)) : '';
        $times = $this->times === 'hourly'
            ? $clock($this->from).' – '.$clock($this->until).', প্রতি '.Order::banglaDigits((int) $this->every_hours).' ঘণ্টায়'
            : $clock($this->at);

        return $days.' · '.$times;
    }

    /** @return array{done: int, total: int} the last 7 days */
    public function lastWeek(): array
    {
        $q = $this->tasks()->where('day', '>=', now(DhakaTime::TZ)->subDays(6)->toDateString());

        return ['done' => (clone $q)->where('status', 'done')->count(), 'total' => $q->count()];
    }
}
