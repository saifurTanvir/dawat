<?php

namespace App\Models;

use App\Casts\AsGeoPoint;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Services\Money\PayModes;
use App\Support\Geo\LocationFuzzer;
use Carbon\CarbonInterface;
use Database\Factories\KitchenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Carbon;

#[Fillable(['platform_fee_type', 'platform_fee_value', 'delivery_cut_type', 'delivery_cut_value',
    'user_id', 'display_name', 'area_id', 'pickup_address', 'location', 'status',
    'allow_call', 'allow_message', 'allow_comment', 'allow_order', 'contact_phone', 'contact_name', 'max_regular_customers', 'reach_m', 'daily_plates', 'pay_cycle', 'pay_weekday', 'pay_monthday', 'max_posts_per_slot', 'sets_price', 'cook_pay_paisa', 'no_menu'])]
#[Hidden(['location', 'public_location', 'pickup_address'])]
class Kitchen extends Model
{
    /** @use HasFactory<KitchenFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'location' => AsGeoPoint::class,
            'cutoffs' => 'array', // F177: the admin's times for this one person
            'public_location' => AsGeoPoint::class,
            'status' => KitchenStatus::class,
            'sets_price' => 'boolean',
            'cook_pay_paisa' => 'integer', // F262
            'approved_at' => 'datetime',
            'allow_call' => 'boolean',
            'allow_message' => 'boolean',
            'allow_comment' => 'boolean',
            'allow_order' => 'boolean',
            'rating_avg' => 'decimal:2',
            'rating_count' => 'integer',
            'max_regular_customers' => 'integer',
            'reach_m' => 'integer',
            'daily_plates' => 'integer',
            'max_posts_per_slot' => 'integer',
            'pay_weekday' => 'integer',
            'pay_monthday' => 'integer',
            'contact_verified_at' => 'datetime',
            'pending_contact_requested_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A new home gets a new public point; the same home keeps its point
        // forever, so repeated queries can't average the offset away.
        static::saving(function (Kitchen $kitchen) {
            if ($kitchen->isDirty('location')) {
                $kitchen->public_location = $kitchen->location ? LocationFuzzer::fuzz($kitchen->location) : null;
            }
        });
        // F262: her pay reaches her boxes from today on that aren't settled
        static::updated(function (Kitchen $kitchen) {
            if ($kitchen->wasChanged(['sets_price', 'cook_pay_paisa'])) {
                PayModes::refreshKitchen($kitchen);
            }
        });
    }

    /** F125 (owner, 30 Nov): one meal from a cook per meal of the day, unless the admin allows her more. */
    public const POSTS_PER_SLOT = 1;

    public function postsPerSlot(): int
    {
        return max(1, $this->max_posts_per_slot ?? self::POSTS_PER_SLOT);
    }

    /** F110: Sunday first, as Carbon's dayOfWeek. */
    public const WEEKDAYS = ['রবিবার', 'সোমবার', 'মঙ্গলবার', 'বুধবার', 'বৃহস্পতিবার', 'শুক্রবার', 'শনিবার'];

    /** F110: does she take her money on this (Dhaka) day? Daily, once a week on her day, or (F219) once a month. */
    public function paidOn(CarbonInterface $day): bool
    {
        return match ($this->pay_cycle) {
            'weekly' => $this->pay_weekday === null || $this->pay_weekday === $day->dayOfWeek,
            'monthly' => $day->day === min(28, max(1, (int) ($this->pay_monthday ?? 1))),
            default => true,
        };
    }

    /** "প্রতিদিন", "প্রতি বৃহস্পতিবার" or (F219) "প্রতি মাসের ১ তারিখ" */
    public function payLabel(): string
    {
        return match (true) {
            $this->pay_cycle === 'weekly' && $this->pay_weekday !== null => 'প্রতি '.self::WEEKDAYS[$this->pay_weekday],
            $this->pay_cycle === 'monthly' => 'প্রতি মাসের '.Order::banglaDigits(min(28, max(1, (int) ($this->pay_monthday ?? 1)))).' তারিখ',
            default => 'প্রতিদিন',
        };
    }

    /** F219: her next money day from (and including) $from. */
    public function nextPayDay(?CarbonInterface $from = null): Carbon
    {
        $d = Carbon::parse(($from ?? now('Asia/Dhaka'))->toDateString(), 'Asia/Dhaka');
        for ($i = 0; $i < 32 && ! $this->paidOn($d); $i++) {
            $d->addDay();
        }

        return $d;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function contactEvents(): HasManyThrough
    {
        return $this->hasManyThrough(ContactEvent::class, Post::class);
    }

    /** F25: regular customers paired with this cook (open pairings). */
    /** F35: areas where this kitchen's new posts also show. */
    /** F47: customers' reviews of her boxes. */
    public function reviews(): HasMany
    {
        return $this->hasMany(BoxReview::class);
    }

    /** F43: standing daily menus, one per meal. */
    public function menus(): HasMany
    {
        return $this->hasMany(KitchenMenu::class)->orderByRaw("FIELD(meal_slot, 'breakfast', 'lunch', 'snack', 'dinner')");
    }

    public function reachAreas(): BelongsToMany
    {
        return $this->belongsToMany(Area::class, 'kitchen_reach_areas');
    }

    /** F151: her other numbers (WhatsApp, calls) — team and area manager only. */
    public function phones(): HasMany
    {
        return $this->hasMany(KitchenPhone::class)->orderBy('id');
    }

    public function pairings(): HasMany
    {
        return $this->hasMany(Pairing::class)->whereNull('ended_at');
    }

    /** F49: every pairing, past and present. */
    public function allPairings(): HasMany
    {
        return $this->hasMany(Pairing::class);
    }

    /** F49: every box from this kitchen. */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** F49: what Dawat paid her. */
    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class)->where('kind', 'cook');
    }

    /** F129: plates she gives regular customers each meal ("দিনে কত প্লেট দেবেন"); not answered = 1. */
    public const DEFAULT_DAILY_PLATES = 1;

    /** F129: what the admin can set; the cook herself picks 1 or 2. @return array<int, string> */
    public static function dailyPlateOptions(): array
    {
        return collect(range(1, 10))->mapWithKeys(fn (int $n) => [$n => Order::banglaDigits((string) $n).' প্লেট'])->all();
    }

    public function platesPerDay(): int
    {
        return max(1, (int) ($this->daily_plates ?: self::DEFAULT_DAILY_PLATES));
    }

    /**
     * F129: plates of one meal (lunch, dinner…) already promised to her regular
     * customers, as SQL. $exceptCustomerId is left out, so a customer who already
     * has her can keep her.
     */
    public static function bookedPlatesSql(string $slot, ?int $exceptCustomerId = null): string
    {
        $slot = MealSlot::from($slot)->value; // only the four known values reach the SQL

        return "(SELECT COALESCE(SUM(c.plates), 0) FROM pairings p JOIN customers c ON c.id = p.customer_id
            WHERE p.kitchen_id = kitchens.id AND p.ended_at IS NULL AND JSON_CONTAINS(c.meal_slots, '\"{$slot}\"')"
            .($exceptCustomerId ? ' AND p.customer_id <> '.(int) $exceptCustomerId : '').')';
    }

    /** SQL: her plates a day, as the cook or the admin set them (not answered = 1). */
    public static function capSql(): string
    {
        return 'GREATEST(COALESCE(kitchens.daily_plates, '.self::DEFAULT_DAILY_PLATES.'), 1)';
    }

    /** SQL: in every meal this customer takes, their plates still fit. */
    public static function hasRoomSql(Customer $customer): string
    {
        return collect($customer->meal_slots ?: [MealSlot::Lunch->value])
            ->map(fn (string $slot) => self::bookedPlatesSql($slot, $customer->id).' + '.max(1, (int) $customer->plates).' <= '.self::capSql())
            ->implode(' AND ');
    }

    /** SQL: some meal has more plates booked than she gives. */
    public static function overBookedSql(): string
    {
        return '('.collect(MealSlot::cases())->map(fn (MealSlot $m) => self::bookedPlatesSql($m->value).' > '.self::capSql())->implode(' OR ').')';
    }

    /** SQL: every meal still has at least one plate free. */
    public static function hasAnyRoomSql(): string
    {
        return '('.collect(MealSlot::cases())->map(fn (MealSlot $m) => self::bookedPlatesSql($m->value).' < '.self::capSql())->implode(' AND ').')';
    }

    /** Plates already booked in the fullest of this customer's meals (others than them). */
    public function bookedPlates(Customer $customer): int
    {
        return (int) collect($customer->meal_slots ?: [MealSlot::Lunch->value])
            ->map(fn (string $slot) => (int) static::query()->whereKey($this->id)
                ->selectRaw(self::bookedPlatesSql($slot, $customer->id).' as booked')->value('booked'))
            ->max();
    }

    /**
     * F55 → F129 (owner, 1 Dec): a cook takes regular customers only up to the plates
     * set for her per meal (default 1, the admin can set more). With $customer: is
     * there room for them in each of their meals (they keep her if they have her)?
     */
    public function isFreeForRegular(?Customer $customer = null): bool
    {
        if (! $customer) {
            return static::query()->whereKey($this->id)->whereRaw(self::hasAnyRoomSql())->exists();
        }

        return static::query()->whereKey($this->id)->whereRaw(self::hasRoomSql($customer))->exists();
    }

    public function isApproved(): bool
    {
        return $this->status === KitchenStatus::Approved;
    }

    /** True once the cook has finished the one-time setup and can be approved. */
    public function isSetUp(): bool
    {
        return $this->location !== null && $this->area_id !== null;
    }

    /** F119: her area is one where posts are open (Badda for now). */
    public function postsOpen(): bool
    {
        $ids = Area::postsOpenIds();

        return $ids === null || in_array((int) $this->area_id, $ids, true);
    }

    /** The number buyers reach: a shahidar's if the cook chose one, otherwise the cook's. */
    public function publicContactPhone(): string
    {
        return $this->contact_phone ?: $this->user->phone;
    }

    /** A contact number is waiting for the cook's OTP or an admin. */
    public function hasPendingContact(): bool
    {
        return $this->pending_contact_phone !== null;
    }

    /** Ask to use another number; nothing changes for buyers until it is confirmed. */
    public function requestContact(string $phone, string $name, string $method): void
    {
        $this->forceFill([
            'pending_contact_phone' => $phone,
            'pending_contact_name' => $name,
            'pending_contact_method' => $method,
            'pending_contact_requested_at' => now(),
        ])->save();
    }

    /** The pending number becomes the one buyers reach. $via: otp | admin */
    public function confirmPendingContact(string $via): void
    {
        $this->forceFill([
            'contact_phone' => $this->pending_contact_phone,
            'contact_name' => $this->pending_contact_name,
            'contact_verified_via' => $via,
            'contact_verified_at' => now(),
        ])->clearPendingContact();
    }

    public function clearPendingContact(): void
    {
        $this->forceFill([
            'pending_contact_phone' => null,
            'pending_contact_name' => null,
            'pending_contact_method' => null,
            'pending_contact_requested_at' => null,
        ])->save();
    }

    /** Back to the cook's own number. */
    public function removeContact(): void
    {
        $this->forceFill([
            'contact_phone' => null,
            'contact_name' => null,
            'contact_verified_via' => null,
            'contact_verified_at' => null,
        ])->clearPendingContact();
    }

    public function approve(User $admin): void
    {
        $this->forceFill([
            'status' => KitchenStatus::Approved,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'rejection_reason' => null,
        ])->save();
    }

    public function reject(User $admin, string $reason): void
    {
        $this->forceFill([
            'status' => KitchenStatus::Rejected,
            'approved_at' => null,
            'approved_by' => $admin->id,
            'rejection_reason' => $reason,
        ])->save();
    }

    public function suspend(User $admin, string $reason): void
    {
        $this->forceFill([
            'status' => KitchenStatus::Suspended,
            'approved_by' => $admin->id,
            'rejection_reason' => $reason,
        ])->save();
    }
}
