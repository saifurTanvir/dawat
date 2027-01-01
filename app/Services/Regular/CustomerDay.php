<?php

namespace App\Services\Regular;

use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Kitchens\CookDay;
use App\Services\Money\BoxCost;
use App\Services\Money\CustomerPrice;
use App\Services\Money\Offers;
use App\Services\Money\PayModes;
use App\Services\Orders\BookingPlanner;
use App\Services\Orders\BoxLabels;
use App\Services\Push\Push;
use App\Services\Settings\Cutoffs;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Simple customer journey (owner, 3 Dec; staging first). Four pages:
 * আজকের খাবার, টাকার হিসাব, দেওয়া টাকা, সেটিংস.
 *
 * - Home: today's boxes, and "কাল খাবার নেবেন?" per meal — until midnight
 *   (a "no" is a MealChoice skip for tomorrow). Unanswered means yes — or, F266, no (NoAnswer).
 * - Settings: which days of the week, what they don't eat, what they like, and
 *   whole days off (both meals). Everything counts from the next day: it must be
 *   told by midnight the day before.
 * - Just after midnight the cook and the area manager hear who is not eating today.
 */
class CustomerDay
{
    // How far ahead days off can be set, and until when tomorrow can change, are the admin's: Cutoffs.

    public function __construct(private readonly BookingPlanner $planner) {}

    public static function now(): Carbon
    {
        return now(DhakaTime::TZ);
    }

    public static function tomorrow(): string
    {
        return self::now()->addDay()->toDateString();
    }

    /** Can tomorrow still change? Until the admin's time today (midnight by default). */
    public static function tomorrowOpen(?Customer $customer = null): bool
    {
        return ! Cutoffs::passed('customer_tomorrow_until', self::now(), $customer);
    }

    /** The first day the customer can still change: tomorrow, or the day after once tomorrow is closed. */
    public static function firstOpenDay(?Customer $customer = null): string
    {
        return self::now()->addDays(self::tomorrowOpen($customer) ? 1 : 2)->toDateString();
    }

    public static function daysAhead(?Customer $customer = null): int
    {
        return Cutoffs::number('customer_days_ahead', $customer);
    }

    private static function closedMessage(?Customer $customer = null): string
    {
        return 'কালকের কথা আজ '.Cutoffs::clockOf('customer_tomorrow_until', $customer).' মধ্যে জানাতে হয়। এখন বদলাতে এলাকা ম্যানেজারকে ফোন করুন।';
    }

    /** Everything the home page shows. */
    public function page(Customer $customer): array
    {
        $pairing = $customer->pairing()->with('shahidar')->first();
        $tomorrow = self::tomorrow();
        $days = $customer->weekdaysOn($tomorrow);

        return [
            'status' => $customer->status->value,
            'status_label' => $customer->status->getLabel(),
            'paired' => (bool) $pairing,
            'needs_days' => $days === [],
            'today' => $this->today($customer),
            'tomorrow' => [
                'date' => $tomorrow,
                'label' => 'কাল '.CookDay::dayName($tomorrow),
                'day_off' => CustomerPause::where('customer_id', $customer->id)->covering($tomorrow)->exists(),
                'not_a_day' => $days !== [] && ! $customer->takesOn($tomorrow),
                'meals' => $this->tomorrowMeals($customer),
                'open' => self::tomorrowOpen($customer),
                'until' => Cutoffs::clock('customer_tomorrow_until', $customer),
                'until_of' => Cutoffs::clockOf('customer_tomorrow_until', $customer),
                'menu_at' => Cutoffs::at('menu_until', $pairing?->kitchen), // F162: when tomorrow's dish and price are known
                'must_confirm' => NoAnswer::mustConfirm($customer, $tomorrow), // F266
            ],
            'shahidar' => $pairing?->shahidar ? ['name' => $pairing->shahidar->name, 'phone' => $pairing->shahidar->phone] : null,
        ];
    }

    /** "কাল দুপুরে নেবেন?" — a no is a skip for tomorrow; a yes takes it back. */
    public function setTomorrow(Customer $customer, MealSlot $slot, bool $taking): void
    {
        $tomorrow = self::tomorrow();
        if (! self::tomorrowOpen($customer)) {
            throw ValidationException::withMessages(['meal_slot' => self::closedMessage($customer)]);
        }
        $choice = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $tomorrow)->where('meal_slot', $slot->value)->first();
        // F176: a day added for them by hand can be said no to like any other.
        $extra = $choice?->choice === 'extra';
        if (! $extra && ! in_array($slot->value, $customer->meal_slots ?? [], true)) {
            throw ValidationException::withMessages(['meal_slot' => 'এই বেলার খাবার আপনার বুকিংয়ে নেই।']);
        }
        if (! $extra && (CustomerPause::where('customer_id', $customer->id)->covering($tomorrow)->exists() || ! $customer->takesOn($tomorrow))) {
            throw ValidationException::withMessages(['meal_slot' => 'কাল আপনার খাবারের দিন বন্ধ আছে — সেটিংসে গিয়ে বদলান।']);
        }

        if ($taking) {
            if ($choice?->choice === 'skip') {
                $choice->delete();
            }
            NoAnswer::confirm($customer, $tomorrow, $slot, $customer->user); // F266: a yes counts

            return;
        }
        NoAnswer::unconfirm($customer, $tomorrow, $slot);
        $pairing = $customer->pairing()->first();
        $skip = MealChoice::updateOrCreate(
            ['customer_id' => $customer->id, 'service_date' => $tomorrow, 'meal_slot' => $slot->value],
            [
                'choice' => 'skip', 'wish' => null, 'menu_title' => null,
                'kitchen_id' => $pairing?->kitchen_id, 'shahidar_id' => $pairing?->shahidar_id,
                // Told the day before: nothing for the area manager to arrange.
                'status' => 'handled', 'handled_at' => now(), 'handled_note' => 'আগের দিন অ্যাপে জানিয়েছেন',
            ],
        );
        // F188: Customer Experience hears of it (and may call to ask why).
        CxIssues::forChoice($skip, 'skip', ($customer->user?->name ?: $customer->user?->phone).' কাল '.$slot->of().' খাবেন না', 'আগের দিন অ্যাপে জানিয়েছেন।');
    }

    /** The settings page. */
    public function settings(Customer $customer): array
    {
        $tomorrow = self::tomorrow();
        $weekdays = $customer->weekdaysOn($tomorrow);
        $pauses = CustomerPause::where('customer_id', $customer->id)->whereDate('ends_on', '>=', $tomorrow)->get();
        $days = [];
        $first = self::firstOpenDay($customer);
        for ($i = 1; $i <= self::daysAhead($customer); $i++) {
            $d = self::now()->addDays($i);
            $date = $d->toDateString();
            $days[] = [
                'date' => $date,
                'label' => ($i === 1 ? 'কাল, ' : '').CookDay::dayName($date),
                'weekday' => $d->dayOfWeek,
                'off' => $pauses->contains(fn (CustomerPause $p) => $p->starts_on->toDateString() <= $date && $p->ends_on->toDateString() >= $date),
                'locked' => $date < $first,
            ];
        }

        return [
            'weekdays' => $weekdays,
            'food_avoid' => $customer->food_avoid,
            'food_prefs' => $customer->food_prefs,
            'meals' => collect(MealSlot::cases())->filter(fn (MealSlot $s) => in_array($s->value, $customer->meal_slots ?? [], true))->map(fn (MealSlot $s) => $s->label())->values(),
            'days' => $days,
            'weekday_labels' => Customer::WEEKDAY_LABELS,
            'until' => Cutoffs::clock('customer_tomorrow_until', $customer),
            'until_of' => Cutoffs::clockOf('customer_tomorrow_until', $customer),
        ];
    }

    /** Days of the week (from tomorrow), and the two notes for the cook. */
    public function saveSettings(Customer $customer, array $weekdays, ?string $avoid, ?string $prefs): void
    {
        $weekdays = collect($weekdays)->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
        $current = $customer->weekdaysOn(BookingPlanner::today());
        $same = $weekdays === collect($current)->sort()->values()->all();

        $customer->forceFill([
            'food_avoid' => filled($avoid) ? mb_substr(trim($avoid), 0, 300) : null,
            'food_prefs' => filled($prefs) ? mb_substr(trim($prefs), 0, 300) : null,
            'weekdays_next' => $same ? null : $weekdays,
            'weekdays_next_from' => $same ? null : self::firstOpenDay($customer),
        ])->save();
    }

    /** One whole day off (both meals), or back on. From tomorrow only. */
    public function setDayOff(Customer $customer, string $date, bool $off, ?User $by): void
    {
        $tomorrow = self::tomorrow();
        $last = self::now()->addDays(self::daysAhead($customer))->toDateString();
        if ($date === $tomorrow && ! self::tomorrowOpen($customer)) {
            throw ValidationException::withMessages(['date' => self::closedMessage($customer)]);
        }
        if ($date < $tomorrow || $date > $last) {
            throw ValidationException::withMessages(['date' => 'কাল থেকে সামনের '.Order::banglaDigits(self::daysAhead($customer)).' দিনের মধ্যে একটা দিন বাছুন। কোনো দিনের কথা আগের দিন '.Cutoffs::clockOf('customer_tomorrow_until', $customer).' মধ্যে জানাতে হয়।']);
        }

        DB::transaction(function () use ($customer, $date, $off, $by) {
            $covering = CustomerPause::where('customer_id', $customer->id)->covering($date)->lockForUpdate()->first();
            if ($off) {
                if (! $covering) {
                    $this->planner->pause($customer, $date, $date, $by?->id, 'অ্যাপে দিন বন্ধ');
                }

                return;
            }
            if (! $covering) {
                return;
            }
            // Back on: the day comes out of the days off around it.
            $start = $covering->starts_on->toDateString();
            $end = $covering->ends_on->toDateString();
            $before = Carbon::parse($date)->subDay()->toDateString();
            $after = Carbon::parse($date)->addDay()->toDateString();
            if ($start < $date) {
                $covering->replicate()->fill(['starts_on' => $start, 'ends_on' => $before])->save();
            }
            if ($end > $date) {
                $covering->replicate()->fill(['starts_on' => $after, 'ends_on' => $end])->save();
            }
            $covering->delete();
        });
    }

    /**
     * Just after midnight: the day changes promised by midnight take effect, and
     * each cook and area manager hears who is not eating today.
     *
     * @return int customers not eating a meal today
     */
    public function applyMidnight(): int
    {
        $today = BookingPlanner::today();
        // F266: meals nobody said yes to (where a yes is needed) don't go — before the cook's count below.
        app(NoAnswer::class)->applyCustomers($this->planner, $today);
        Customer::whereNotNull('weekdays_next_from')->whereDate('weekdays_next_from', '<=', $today)->get()
            ->each(fn (Customer $c) => $c->forceFill(['weekdays' => $c->weekdays_next, 'weekdays_next' => null, 'weekdays_next_from' => null])->save());

        $off = 0;
        $byKitchen = [];
        $byShahidar = [];
        Pairing::open()->whereHas('customer', fn ($q) => $q->where('status', CustomerStatus::Active))->with(['customer.user'])->get()
            ->each(function (Pairing $p) use ($today, &$off, &$byKitchen, &$byShahidar) {
                $c = $p->customer;
                if (! $c->takesOn($today)) {
                    return; // not one of their days anyway
                }
                $paused = CustomerPause::where('customer_id', $c->id)->covering($today)->exists();
                $skips = MealChoice::where('customer_id', $c->id)->whereDate('service_date', $today)->where('choice', 'skip')
                    ->pluck('meal_slot')->map(fn ($s) => $s instanceof MealSlot ? $s->value : $s)->all();
                foreach ($c->meal_slots ?? [] as $slot) {
                    if (! $paused && ! in_array($slot, $skips, true)) {
                        continue;
                    }
                    $off++;
                    $byKitchen[$p->kitchen_id][$slot] = ($byKitchen[$p->kitchen_id][$slot] ?? 0) + 1;
                    $byShahidar[$p->shahidar_id][] = ($c->user?->name ?? 'একজন গ্রাহক').' ('.MealSlot::from($slot)->label().')';
                }
            });

        foreach ($byKitchen as $kitchenId => $slots) {
            $kitchen = Kitchen::find($kitchenId);
            $what = collect($slots)->map(fn ($n, $slot) => MealSlot::from($slot)->of().' '.Order::banglaDigits((string) $n).' জন')->implode(', ');
            Push::toUser($kitchen->user_id, 'আজ কয়েকজন গ্রাহক খাবেন না', "আজ {$what} গ্রাহক খাবার নেবেন না — সেই মতো রান্না করুন।", '/cook', 'cook-offs-'.$today);
        }
        foreach ($byShahidar as $userId => $names) {
            Push::toUser($userId, 'আজ যাঁরা খাবেন না', implode(', ', $names), '/shahidar', 'am-offs-'.$today);
        }

        return $off;
    }

    /** What the cook reads before cooking: each customer's notes, without names. */
    public static function tastes(iterable $customers): array
    {
        return collect($customers)
            ->filter(fn (Customer $c) => filled($c->food_avoid) || filled($c->food_prefs))
            ->map(fn (Customer $c) => ['avoid' => $c->food_avoid, 'prefs' => $c->food_prefs])
            ->values()->all();
    }

    private function today(Customer $customer): array
    {
        return Order::where('customer_id', $customer->id)->whereDate('service_date', BookingPlanner::today())
            ->where('status', '!=', OrderStatus::Cancelled)->get()
            // In the day's order (lunch before dinner), not the alphabet's.
            ->sortBy(fn (Order $o) => array_search($o->meal_slot, MealSlot::cases(), true))
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'meal' => $o->meal_slot->label(),
                // F211: each meal's header has its own colour.
                'meal_slot' => $o->meal_slot->value,
                'title' => $o->title,
                'plates' => $o->plates,
                ...$o->priceTag(), // F217: with the offer, if any
                // F179: an office trip's delivery is settled when the boxes reach the office.
                'estimate' => $o->office_drop_id !== null && in_array($o->status, [OrderStatus::Booked, OrderStatus::Asking, OrderStatus::PickedUp], true),
                'status' => $o->status->value,
                'status_label' => $o->status->label(),
                'spot' => BoxLabels::spot($o),
                'delivery_code' => in_array($o->status, [OrderStatus::Booked, OrderStatus::PickedUp], true) ? $o->delivery_code : null,
                // F30: today's price is above their limit — "নেব" until ask_until.
                'can_accept' => $o->status === OrderStatus::Asking,
                // F171: arrived (or could not) — folds to one line.
                'done' => in_array($o->status, [OrderStatus::Delivered, OrderStatus::Failed], true),
            ])->values()->all();
    }

    public function tomorrowMeals(Customer $customer): array
    {
        $tomorrow = self::tomorrow();
        $skips = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $tomorrow)->where('choice', 'skip')
            ->pluck('meal_slot')->map(fn ($s) => $s instanceof MealSlot ? $s->value : $s)->all();
        // F176: added by the admin or area manager outside their days.
        $extra = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $tomorrow)->where('choice', 'extra')
            ->pluck('meal_slot')->map(fn ($s) => $s instanceof MealSlot ? $s->value : $s)->all();

        $kitchenId = $customer->pairing?->kitchen_id;

        return collect(MealSlot::cases())
            ->filter(fn (MealSlot $s) => in_array($s->value, $customer->meal_slots ?? [], true) || in_array($s->value, $extra, true))
            ->map(function (MealSlot $s) use ($skips, $extra, $kitchenId, $tomorrow, $customer) {
                // F162: tomorrow's dish and price, once the cook has sent it (or 9pm set it).
                $menu = $kitchenId ? CookMenu::for($kitchenId, $tomorrow, $s) : null;
                // F179: an office customer's delivery is their trip's likely share.
                $quote = $menu ? CustomerPrice::forCustomer($menu->price_paisa, $customer, $tomorrow, $s) : null;
                $price = $quote['paisa'] ?? null;
                // F217: an offer given to them for tomorrow — the plate's price before it and after
                $off = $price !== null ? Offers::customerOffOn($customer, $tomorrow, (int) $menu->price_paisa, $price - (int) $menu->price_paisa - BoxCost::customerPerPlate(), BoxCost::customerPerPlate()) : 0;
                $full = $price;
                $price = $price !== null ? $price - $off : null;

                return [
                    'meal_slot' => $s->value,
                    'label' => $s->label(),
                    // F266: where a yes is needed, unanswered is neither (null) — and goes as no at midnight
                    'taking' => in_array($s->value, $skips, true) ? false
                        : (in_array($s->value, $extra, true) || ! NoAnswer::mustConfirm($customer, $tomorrow) || NoAnswer::confirmed($customer, $tomorrow, $s) ? true : null),
                    'extra' => in_array($s->value, $extra, true),
                    'menu' => $menu?->title,
                    'price_taka' => $price !== null ? intdiv($price, 100) : null,
                    'full_taka' => $full !== null ? intdiv($full, 100) : null,
                    'offer_taka' => intdiv($off, 100),
                    'estimate' => (bool) ($quote['estimate'] ?? false),
                    'over_limit' => PayModes::flatFor($customer) === null && $price !== null && $customer->max_price_paisa !== null && $price > $customer->max_price_paisa,
                ];
            })
            ->values()->all();
    }
}
