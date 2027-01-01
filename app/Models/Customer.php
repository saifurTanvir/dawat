<?php

namespace App\Models;

use App\Casts\AsGeoPoint;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Services\Money\PayModes;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\OfficeDrops;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A regular customer (F25) with a standing booking (F26). */
/** F55: `location` is the home pin, for admins only; set it directly, never mass-assign. */
#[Hidden(['location'])]
#[Fillable(['user_id', 'area_id', 'company_id', 'address', 'note', 'status', 'meal_slots', 'plates', 'max_price_paisa', 'weekdays', 'weekdays_next', 'weekdays_next_from', 'food_avoid', 'food_prefs', 'source', 'billing', 'pay_weekday', 'pay_monthday', 'is_receiver', 'price_mode', 'flat_price_paisa', 'no_answer'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    /** Every day of the week, 0 = Sunday … 6 = Saturday. */
    public const ALL_WEEKDAYS = [0, 1, 2, 3, 4, 5, 6];

    public const WEEKDAY_LABELS = ['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহস্পতি', 'শুক্র', 'শনি'];

    protected static function booted(): void
    {
        // Owner, 8 Dec: an office set after today's boxes were made still groups them.
        static::updated(function (Customer $customer) {
            if ($customer->wasChanged('company_id')) {
                app(OfficeDrops::class)->rehome($customer);
            }
            // F262: a new price reaches their boxes from today on that aren't paid or billed
            if ($customer->wasChanged(['price_mode', 'flat_price_paisa'])) {
                PayModes::refreshCustomer($customer);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => CustomerStatus::class,
            'cutoffs' => 'array',
            'is_receiver' => 'boolean', // F182: takes the office's trip for the team // F177: the admin's times for this one person
            'meal_slots' => 'array',
            'weekdays' => 'array',
            'weekdays_next' => 'array',
            'weekdays_next_from' => 'date',
            'plates' => 'integer',
            'max_price_paisa' => 'integer',
            'flat_price_paisa' => 'integer', // F262
            'pay_weekday' => 'integer',
            'pay_monthday' => 'integer',
            'location' => AsGeoPoint::class,
            'declined_at' => 'datetime', // owner, 21 Dec: "খাবার নেবেন না"
        ];
    }

    /** F39: how this customer pays. */
    public const BILLING_LABELS = ['each' => 'প্রতিবার নগদ', 'weekly' => 'সাপ্তাহিক বিল', 'monthly' => 'মাসিক বিল'];

    /** F219: a weekly customer pays on this weekday (Carbon dayOfWeek, Sunday 0) — Saturday unless set. */
    public function payWeekday(): int
    {
        return $this->pay_weekday ?? 6;
    }

    /** F219: a monthly customer pays on this day of the month (1–28) — the 1st unless set. */
    public function payMonthday(): int
    {
        return min(28, max(1, (int) ($this->pay_monthday ?? 1)));
    }

    /** F219: is this (Dhaka) day their bill day? */
    public function billDayOn(CarbonInterface $day): bool
    {
        return match ($this->billing) {
            'weekly' => $day->dayOfWeek === $this->payWeekday(),
            'monthly' => $day->day === $this->payMonthday(),
            default => false,
        };
    }

    /** F219: their next bill day from (and including) $from. */
    public function nextBillDay(?CarbonInterface $from = null): ?\Illuminate\Support\Carbon
    {
        if (! $this->paysByBill()) {
            return null;
        }
        $d = \Illuminate\Support\Carbon::parse(($from ?? now('Asia/Dhaka'))->toDateString(), 'Asia/Dhaka');
        for ($i = 0; $i < 32 && ! $this->billDayOn($d); $i++) {
            $d->addDay();
        }

        return $d;
    }

    /** F219: "প্রতি শনিবার" / "প্রতি মাসের ১ তারিখ" / "প্রতিবার নগদ" */
    public function payDayLabel(): string
    {
        return match ($this->billing) {
            'weekly' => 'প্রতি '.Kitchen::WEEKDAYS[$this->payWeekday()],
            'monthly' => 'প্রতি মাসের '.Order::banglaDigits($this->payMonthday()).' তারিখ',
            default => 'প্রতিবার নগদ',
        };
    }

    public function paysByBill(): bool
    {
        return in_array($this->billing, ['weekly', 'monthly'], true);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class)->latest('id');
    }

    /** F49: reviews this customer gave. */
    public function reviews(): HasMany
    {
        return $this->hasMany(BoxReview::class, 'user_id', 'user_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function pairings(): HasMany
    {
        return $this->hasMany(Pairing::class)->latest('started_at');
    }

    /** The open pairing, if any. */
    public function pairing(): HasOne
    {
        return $this->hasOne(Pairing::class)->whereNull('ended_at')->latestOfMany('started_at');
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(CustomerPause::class)->orderBy('starts_on');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Today's boxes (Dhaka date). */
    public function todayOrders(): HasMany
    {
        return $this->hasMany(Order::class)->whereDate('service_date', BookingPlanner::today())->orderBy('id');
    }

    /** Days off that have not ended yet. */
    public function upcomingPauses(): HasMany
    {
        return $this->hasMany(CustomerPause::class)->whereDate('ends_on', '>=', BookingPlanner::today())->orderBy('starts_on');
    }

    public function isPausedOn(string $date): bool
    {
        return $this->pauses()->covering($date)->exists();
    }

    /**
     * The days that count on this date: a change made in settings counts from the
     * day after it was made (told by midnight, like a day off).
     *
     * @return list<int>
     */
    public function weekdaysOn(string $date): array
    {
        $days = $this->weekdays_next_from && $this->weekdays_next_from->toDateString() <= $date
            ? $this->weekdays_next : $this->weekdays;

        return array_map('intval', $days ?? []);
    }

    public function takesOn(string $date): bool
    {
        return in_array(Carbon::parse($date, DhakaTime::TZ)->dayOfWeek, $this->weekdaysOn($date), true);
    }

    public function isActive(): bool
    {
        return $this->status === CustomerStatus::Active;
    }

    /** "দুপুর, রাত · ১ প্লেট · রবি–শনি" style summary for lists. */
    public function bookingSummary(): string
    {
        $slots = collect(MealSlot::cases())->filter(fn (MealSlot $m) => in_array($m->value, $this->meal_slots, true))
            ->map(fn (MealSlot $m) => $m->label())->implode(', ');
        $days = collect($this->weekdays)->sort()->values();
        $dayText = match (true) {
            $days->count() === 7 => 'প্রতিদিন',
            $days->isEmpty() => 'কোনো দিন বাছা নেই', // F174
            default => $days->map(fn ($d) => self::WEEKDAY_LABELS[$d] ?? '')->implode(', '),
        };

        $plates = Order::banglaDigits($this->plates);

        $limit = $this->max_price_paisa ? ' · প্লেট সর্বোচ্চ ৳'.Order::banglaDigits(intdiv($this->max_price_paisa, 100)) : '';

        return "{$slots} · {$plates} প্লেট · {$dayText}{$limit}";
    }

    /** F68: the office this customer eats with, if any. */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
