<?php

namespace App\Services\Shahidars;

use App\Enums\MealSlot;
use App\Models\CashHandover;
use App\Models\CookMenu;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Services\Money\CashHandovers;
use App\Services\Money\CookLedger;
use App\Services\Money\DoorPayouts;
use App\Services\Orders\Settlements;
use App\Services\Regular\CustomerDay;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Simple area-manager journey (owner, 3 Dec; staging first): the pages besides
 * "আজকের কাজ" (which reads /shahidar/today) — the cash in his hand, and his people.
 */
class AmDay
{
    public function __construct(private readonly Settlements $money, private readonly DoorPayouts $door, private readonly CustomerDay $customers) {}

    /**
     * "হাতের টাকা": what he collected and still holds, which cooks he can pay
     * at their door from it, what goes to Dawat, and what he already handed over.
     */
    public function cash(User $me): array
    {
        // F186: what he holds now — his own collections not yet confirmed by the Operation Head.
        $collected = CashHandovers::heldQuery($me)->with(['customer.user', 'buyer'])->orderByDesc('service_date')->get();
        $head = CashHandovers::headFor($me);
        $waiting = CashHandovers::waitingFrom($me);
        $given = CashHandover::where('from_user_id', $me->id)->whereNotNull('to_user_id')->latest('id')->limit(10)->get();
        $paidCooks = Settlement::where('kind', 'cook')->where('cash_from_shahidar_id', $me->id)->whereNull('offset_settlement_id')
            ->with('kitchen')->latest()->get();
        $door = $this->door->forShahidar($me);

        $handovers = Settlement::where('kind', 'shahidar')->where('shahidar_id', $me->id)->latest()->get()
            ->groupBy(fn (Settlement $s) => $s->created_at->timezone(DhakaTime::TZ)->format('Y-m'))
            ->map(fn (Collection $rows, string $ym) => [
                'month' => $ym,
                'label' => CookLedger::monthLabel($ym),
                'total_paisa' => (int) $rows->sum('amount_paisa'),
                'rows' => $rows->map(fn (Settlement $s) => [
                    'id' => $s->id,
                    'day' => CookDay::dayName($s->created_at->timezone(DhakaTime::TZ)->toDateString()),
                    'amount_paisa' => (int) $s->amount_paisa,
                    'collected_paisa' => (int) $s->gross_paisa,
                    'cooks_paisa' => (int) $s->cook_paid_paisa,
                    'boxes' => (int) $s->orders_count,
                    'note' => $s->note,
                ])->values(),
            ])->values();

        return [
            'held_paisa' => $this->money->cashHeldBy($me),
            'collected_paisa' => (int) $door['collected_paisa'],
            'paid_cooks_paisa' => (int) $door['paid_cooks_paisa'],
            'collected' => $collected->map(fn (Order $o) => [
                'order_id' => $o->id,
                'day' => CookDay::dayName(Carbon::parse($o->service_date)->toDateString()),
                'meal' => $o->meal_slot->label(),
                'customer' => $o->recipient()?->name ?: 'গ্রাহক',
                'amount_paisa' => $o->totalPaisa(),
                'full_paisa' => $o->totalPaisa() + $o->offerOffPaisa(), 'offer_paisa' => $o->offerOffPaisa(), // F217
            ])->values(),
            'paid_cooks' => $paidCooks->map(fn (Settlement $s) => [
                'id' => $s->id,
                'kitchen' => $s->kitchen?->display_name,
                'day' => CookDay::dayName($s->created_at->timezone(DhakaTime::TZ)->toDateString()),
                'amount_paisa' => (int) $s->amount_paisa,
                'confirmed' => $s->cook_confirmed_at !== null,
            ])->values(),
            'cooks_due' => $door['cooks'],
            'handovers' => $handovers,
            // F186 (owner, 11 Dec): the cash goes to the Operation Head, who confirms getting it.
            'head' => $head ? ['name' => $head->name, 'phone' => $head->phone] : null,
            'not_given_paisa' => (int) Order::whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->where('collected_by', $me->id)->whereNull('handover_id')->sum(DB::raw(Order::TOTAL_SQL)),
            'waiting_paisa' => (int) $waiting->sum('amount_paisa'),
            'given' => $given->map(fn (CashHandover $h) => [
                'id' => $h->id,
                'day' => CookDay::dayName($h->created_at->timezone(DhakaTime::TZ)->toDateString()),
                'amount_paisa' => (int) $h->amount_paisa,
                'to' => $h->to?->name,
                'state' => $h->confirmed_at ? 'বুঝে পেয়েছেন ✅' : ($h->rejected_at ? 'বলছেন পাননি — ফোন করুন' : 'বুঝে নেওয়া বাকি'),
            ])->values(),
        ];
    }

    /** "আমার মানুষ": his cooks and customers, and how tomorrow looks. */
    public function people(User $me): array
    {
        $pairings = Pairing::open()->where('shahidar_id', $me->id)
            ->with(['customer.user', 'customer.company', 'kitchen.user'])->get();
        $tomorrow = CustomerDay::tomorrow();

        $customers = $pairings->map(function (Pairing $p) use ($tomorrow) {
            $c = $p->customer;
            $cookOff = ! CookDay::serving($p->kitchen, $tomorrow);
            $dayOff = CustomerPause::where('customer_id', $c->id)->covering($tomorrow)->exists();
            $notDay = ! $c->takesOn($tomorrow);
            $meals = collect($this->customers->tomorrowMeals($c))->map(fn (array $m) => $m + [
                'coming' => $m['taking'] && ! $cookOff && ($m['extra'] || (! $dayOff && ! $notDay)),
            ]);

            return [
                'id' => $c->id,
                'name' => $c->user?->name,
                'phone' => $c->user?->phone,
                'office' => $c->company?->name,
                'address' => $c->company ? null : $c->address,
                'cook' => $p->kitchen->display_name,
                'cook_id' => $p->kitchen_id,
                'meals' => $meals->values(),
                'tomorrow_note' => match (true) {
                    $c->status->value !== 'active' => $c->status->getLabel(),
                    $dayOff => 'কাল দিন বন্ধ রেখেছেন',
                    $notDay => 'কাল খাবারের বার না',
                    $cookOff => 'কাল গৃহিণী খাবার দিচ্ছেন না',
                    default => null,
                },
                'avoid' => $c->food_avoid,
                'prefs' => $c->food_prefs,
            ];
        })->sortBy('name')->values();

        $cooks = $pairings->groupBy('kitchen_id')->map(function (Collection $ps) use ($tomorrow) {
            $k = $ps->first()->kitchen;
            $slots = collect(CookDay::SLOTS)->filter(fn (MealSlot $s) => $ps->contains(fn (Pairing $p) => in_array($s->value, $p->customer->meal_slots ?? [], true)));

            return [
                'id' => $k->id,
                'name' => $k->display_name,
                'owner' => $k->user?->name,
                'phone' => $k->user?->phone,
                'customers' => $ps->count(),
                'serving_tomorrow' => CookDay::serving($k, $tomorrow),
                'today' => $slots->map(fn (MealSlot $s) => [
                    'meal_slot' => $s->value,
                    'label' => $s->label(),
                    // F162: tomorrow's dish, sent the evening before.
                    'sent' => ($m = CookMenu::for($k, $tomorrow, $s)) !== null && ! $m->auto,
                ])->values(),
            ];
        })->sortBy('name')->values();

        return [
            'tomorrow_label' => 'আগামীকাল '.CookDay::dayName($tomorrow),
            'tomorrow' => collect(CookDay::SLOTS)->map(fn (MealSlot $s) => [
                'label' => $s->label(),
                'boxes' => $customers->sum(fn (array $c) => collect($c['meals'])->where('meal_slot', $s->value)->where('coming', true)->count()),
                'off' => $customers->filter(fn (array $c) => collect($c['meals'])->where('meal_slot', $s->value)->where('coming', false)->isNotEmpty())->count(),
            ])->values(),
            'cooks' => $cooks,
            'customers' => $customers,
        ];
    }

    /** Is this cook one of his (an open pairing through him)? */
    public static function hasKitchen(User $me, Kitchen $kitchen): bool
    {
        return Pairing::open()->where('shahidar_id', $me->id)->where('kitchen_id', $kitchen->id)->exists();
    }

    /** Today's page for one of his cooks, to send her menu for her (the same form she has). */
    public static function kitchenDay(Kitchen $kitchen): array
    {
        return app(CookDay::class)->page($kitchen) + ['kitchen' => ['id' => $kitchen->id, 'name' => $kitchen->display_name]];
    }
}
