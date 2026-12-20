<?php

namespace App\Services\Admin;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\DashboardList;
use App\Filament\Pages\Money;
use App\Filament\Support\Links;
use App\Models\Area;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Geo\LaunchZones;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;
use App\Services\Orders\Delivery;
use App\Services\Orders\Settlements;
use App\Services\Settings\Cutoffs;
use App\Support\DhakaTime;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owner, 5 Dec: the dashboard answers "how is today going" and "where must we act now",
 * for all of Dhaka or one zone. Zones are LaunchZones, but here each area counts in one
 * zone only — the first that lists it — so Badda is only in the Badda zone (owner's choice).
 */
class DashboardData
{
    public const SLOTS = [MealSlot::Lunch, MealSlot::Dinner];

    /** Cash with one area manager above this (paisa) shows under "এখনই দেখুন". */
    public const CASH_ALERT_PAISA = 200000;

    /** "রেডি" but not picked up for this long shows under "এখনই দেখুন". */
    public const READY_WAIT_MINUTES = 30;

    /** @var array<int, int>|null area id => zone key */
    private ?array $zoneOfArea = null;

    // ---------- zones ----------

    /** @return array<int, string> zone key => name, in LaunchZones order */
    public static function zones(): array
    {
        return array_keys(LaunchZones::GROUPS);
    }

    /** @return array<int, int> area id => zone key; each area in the first zone that lists it */
    public function zoneOfArea(): array
    {
        if ($this->zoneOfArea !== null) {
            return $this->zoneOfArea;
        }
        $zoneOfName = [];
        foreach (array_values(LaunchZones::GROUPS) as $key => $names) {
            foreach ($names as $name) {
                $zoneOfName[$name] ??= $key;
            }
        }
        $map = [];
        foreach (Area::query()->get(['id', 'name']) as $area) {
            if (isset($zoneOfName[$area->name])) {
                $map[$area->id] = $zoneOfName[$area->name];
            }
        }

        return $this->zoneOfArea = $map;
    }

    /** Area ids of one zone, or null for all of Dhaka. @return list<int>|null */
    public function areaIds(?int $zone): ?array
    {
        if ($zone === null) {
            return null;
        }

        return array_keys(array_filter($this->zoneOfArea(), fn ($z) => $z === $zone));
    }

    // ---------- people ----------

    /** Labels of the lists a dashboard number opens (F149 follow-up: "সবগুলো নম্বর ক্লিকেবল"). */
    public const LISTS = [
        'cooks' => 'অনুমোদিত গৃহিণী',
        'cooks_pending' => 'অনুমোদনের অপেক্ষায় গৃহিণী',
        'cooks_new' => 'এ সপ্তাহে নতুন গৃহিণী',
        'cooks_no_menu' => 'রান্নার কথা জানাননি এমন গৃহিণী',
        'cooks_off_tomorrow' => 'কাল খাবার দেবেন না এমন গৃহিণী',
        'customers' => 'নিয়মিত গ্রাহক',
        'customers_paused' => 'আজ বিরতিতে থাকা গ্রাহক',
        'customers_waiting' => 'গৃহিণী খোঁজা বাকি এমন গ্রাহক',
        'customers_new' => 'এ সপ্তাহে নতুন গ্রাহক',
        'customers_off_tomorrow' => 'কাল খাবেন না বা বিরতিতে থাকা গ্রাহক',
        'customers_tomorrow' => 'কাল যাঁদের বক্স যাবে',
        'managers' => 'এলাকা ম্যানেজার',
        'managers_today' => 'বক্স নিয়ে কাজ করছেন এমন এলাকা ম্যানেজার',
        'managers_cash' => 'হাতে বেশি টাকা আছে এমন এলাকা ম্যানেজার',
        'boxes_total' => 'সব বক্স',
        'boxes_waiting' => 'রান্না চলছে এমন বক্স',
        'boxes_ready' => 'রেডি, নেওয়া বাকি এমন বক্স',
        'boxes_picked' => 'পথে থাকা বক্স',
        'boxes_delivered' => 'পৌঁছেছে এমন বক্স',
        'boxes_left' => 'এখনো পৌঁছায়নি এমন বক্স',
        'boxes_cancelled' => 'বাতিল বা ব্যর্থ বক্স',
        'boxes_self' => 'গ্রাহক নিজে নেবেন এমন বক্স',
        'boxes_late' => 'অনেকক্ষণ রেডি, কেউ নেয়নি এমন বক্স',
        'boxes_nocode' => 'কোড ছাড়া দেওয়া বক্স',
    ];

    /** Area ids for a list: one area if given, else the zone's, else null (all). @return list<int>|null */
    public function scopeAreas(?int $zone, ?int $area = null): ?array
    {
        return $area !== null ? [$area] : $this->areaIds($zone);
    }

    /** Cooks behind a dashboard number. */
    public function kitchenQuery(string $list, ?int $zone, ?int $area = null, ?string $slot = null): Builder
    {
        $areas = $this->scopeAreas($zone, $area);
        $q = Kitchen::query()->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas));

        return match ($list) {
            'cooks_pending' => $q->where('status', KitchenStatus::Pending),
            'cooks_new' => $q->where('status', KitchenStatus::Approved)->where('approved_at', '>=', now()->subDays(7)),
            'cooks_no_menu' => $q->whereIn('id', collect($this->menus($zone))
                ->when($slot !== null, fn ($c) => $c->only($slot))
                ->flatMap(fn ($m) => collect($m['missing'])->map(fn ($r) => $r['kitchen']->id))->unique()->all()),
            'cooks_off_tomorrow' => $q->whereIn('id', $this->cooksOffTomorrow($zone)->pluck('id')),
            default => $q->where('status', KitchenStatus::Approved),
        };
    }

    /**
     * F161 (owner, 7 Dec): customer–cook pairs. "paired" — active customers with an open
     * pairing; "unpaired" — customers still on (active or waiting) with none. By the
     * customer's area, like the other customer numbers.
     */
    public function pairsQuery(string $tab, ?int $zone, ?int $area = null): Builder
    {
        $areas = $this->scopeAreas($zone, $area);
        $q = Customer::query()->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas));

        return $tab === 'unpaired'
            ? $q->whereIn('status', [CustomerStatus::Active, CustomerStatus::Waiting])->whereDoesntHave('pairings', fn ($p) => $p->whereNull('ended_at'))
            : $q->where('status', CustomerStatus::Active)->whereHas('pairings', fn ($p) => $p->whereNull('ended_at'));
    }

    /** @return array{pairs: int, unpaired: int, cooks: int} */
    public function pairCounts(?int $zone): array
    {
        return [
            'pairs' => $this->pairsQuery('paired', $zone)->count(),
            'unpaired' => $this->pairsQuery('unpaired', $zone)->count(),
            'cooks' => Pairing::open()->whereIn('customer_id', $this->pairsQuery('paired', $zone)->select('id'))->distinct()->count('kitchen_id'),
        ];
    }

    /** Regular customers behind a dashboard number. */
    public function customerQuery(string $list, ?int $zone, string $date, ?int $area = null): Builder
    {
        $areas = $this->scopeAreas($zone, $area);
        $q = Customer::query()->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas));
        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();

        return match ($list) {
            'customers_paused' => $q->where('status', CustomerStatus::Active)->whereIn('id', CustomerPause::covering($date)->select('customer_id')),
            'customers_waiting' => $q->where('status', CustomerStatus::Waiting),
            'customers_new' => $q->where('created_at', '>=', now()->subDays(7)),
            'customers_off_tomorrow' => $q->where('status', CustomerStatus::Active)->where(fn ($w) => $w
                ->whereIn('id', MealChoice::whereDate('service_date', $tomorrow)->where('choice', 'skip')->select('customer_id'))
                ->orWhereIn('id', CustomerPause::covering($tomorrow)->select('customer_id'))),
            // Counted where the cook is, like the boxes.
            'customers_tomorrow' => Customer::query()->whereIn('id', $this->expectedOn($tomorrow, $areas)->pluck('customer_id')->unique()->all()),
            default => $q->where('status', CustomerStatus::Active),
        };
    }

    /** Area managers behind a dashboard number. */
    public function managerQuery(string $list, ?int $zone, string $date, ?int $area = null): Builder
    {
        $areas = $this->scopeAreas($zone, $area);
        $q = User::role(Roles::SHAHIDAR)->when($areas !== null, fn ($q) => $q->where(fn ($q) => $q->where('all_areas', true) // owner, 20 Dec
            ->orWhereHas('shahidarAreas', fn ($a) => $a->whereIn('areas.id', $areas))));

        return match ($list) {
            'managers_today' => $q->whereIn('id', $this->orders($zone, $date)->whereNotNull('shahidar_id')->select('shahidar_id')),
            'managers_cash' => $q->whereIn('id', app(Settlements::class)->shahidarCash()->filter(fn ($r) => $r['cash'] >= self::CASH_ALERT_PAISA)->map(fn ($r) => $r['shahidar']->id)->all()),
            default => $q,
        };
    }

    /** Boxes behind a dashboard number; $list is boxes_<step>. */
    public function orderQuery(string $list, ?int $zone, string $date, ?string $slot = null, ?int $area = null): Builder
    {
        $areas = $this->scopeAreas($zone, $area);
        $dead = [OrderStatus::Cancelled, OrderStatus::Failed];
        $open = [OrderStatus::Booked, OrderStatus::Asking];
        $q = Order::query()->whereDate('service_date', $date)
            ->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)))
            ->when($slot !== null && MealSlot::tryFrom($slot), fn ($q) => $q->where('meal_slot', $slot));

        return match ($list) {
            'boxes_waiting' => $q->whereIn('status', $open)->whereNull('ready_at'),
            'boxes_ready' => $q->whereIn('status', $open)->whereNotNull('ready_at'),
            'boxes_picked' => $q->where('status', OrderStatus::PickedUp),
            'boxes_delivered' => $q->where('status', OrderStatus::Delivered),
            'boxes_left' => $q->whereNotIn('status', [...$dead, OrderStatus::Delivered]),
            'boxes_cancelled' => $q->whereIn('status', $dead),
            'boxes_self' => $q->where('receive', 'self')->whereNotIn('status', $dead),
            'boxes_late' => $q->where('status', OrderStatus::Booked)->whereNotNull('shahidar_id')
                ->where(fn ($w) => $w->whereNull('receive')->orWhere('receive', '!=', 'self'))
                ->where('ready_at', '<=', now()->subMinutes(self::READY_WAIT_MINUTES)),
            'boxes_nocode' => $q->where('status', OrderStatus::Delivered)->where('confirm_method', Delivery::BY_SHAHIDAR_TAP),
            default => $q->whereNotIn('status', $dead),
        };
    }

    /** @return array{cooks: int, cooks_pending: int, cooks_new: int, customers: int, customers_waiting: int, customers_paused: int, customers_new: int, managers: int, managers_today: int, zones_live: int} */
    public function people(?int $zone, string $date): array
    {
        $liveZones = collect($this->zoneOfArea())->only(
            Kitchen::where('status', KitchenStatus::Approved)->pluck('area_id')
                ->merge(Customer::where('status', CustomerStatus::Active)->pluck('area_id'))->filter()->unique()->all()
        )->unique()->count();

        $out = [];
        foreach (['cooks', 'cooks_pending', 'cooks_new'] as $k) {
            $out[$k] = $this->kitchenQuery($k, $zone)->count();
        }
        foreach (['customers', 'customers_waiting', 'customers_paused', 'customers_new'] as $k) {
            $out[$k] = $this->customerQuery($k, $zone, $date)->count();
        }
        foreach (['managers', 'managers_today'] as $k) {
            $out[$k] = $this->managerQuery($k, $zone, $date)->count();
        }

        return $out + ['zones_live' => $zone === null ? $liveZones : 1];
    }

    /** Plates cooks give per meal vs plates promised to regular customers. @return array<string, array{label: string, capacity: int, booked: int, free: int}> */
    public function capacity(?int $zone): array
    {
        $areas = $this->areaIds($zone);
        $kitchens = Kitchen::where('status', KitchenStatus::Approved)->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas))->get();
        $out = [];
        foreach (self::SLOTS as $slot) {
            $capacity = (int) $kitchens->sum(fn (Kitchen $k) => $k->platesPerDay());
            $booked = $kitchens->isEmpty() ? 0 : (int) Kitchen::whereIn('id', $kitchens->pluck('id'))
                ->selectRaw('SUM('.Kitchen::bookedPlatesSql($slot->value).') as b')->value('b');
            $out[$slot->value] = ['label' => $slot->label(), 'capacity' => $capacity, 'booked' => $booked, 'free' => max(0, $capacity - $booked)];
        }

        return $out;
    }

    // ---------- today ----------

    /** Orders of a day in a zone (by the cook's area). */
    public function orders(?int $zone, string $date)
    {
        $areas = $this->areaIds($zone);

        return Order::query()->whereDate('service_date', $date)
            ->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)));
    }

    /**
     * Boxes per meal, step by step. "অপেক্ষায়" = booked, not ready yet.
     *
     * @return array<string, array{label: string, total: int, waiting: int, ready: int, picked: int, delivered: int, cancelled: int, self: int}>
     */
    public function funnel(?int $zone, string $date): array
    {
        $rows = $this->orders($zone, $date)->get(['meal_slot', 'status', 'ready_at', 'receive']);
        $out = [];
        foreach (self::SLOTS as $slot) {
            $s = $rows->where('meal_slot', $slot);
            $open = $s->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking]);
            $out[$slot->value] = [
                'label' => $slot->label(),
                'total' => $s->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->count(),
                'waiting' => $open->whereNull('ready_at')->count(),
                'ready' => $open->whereNotNull('ready_at')->count(),
                'picked' => $s->where('status', OrderStatus::PickedUp)->count(),
                'delivered' => $s->where('status', OrderStatus::Delivered)->count(),
                'cancelled' => $s->whereIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->count(),
                'self' => $s->where('receive', 'self')->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->count(),
            ];
        }

        return $out;
    }

    /**
     * Cooks with regular customers today: sent "আজ কী রান্না করবেন" or not.
     *
     * @return array<string, array{label: string, expected: int, sent: int, missing: list<array{kitchen: Kitchen, people: int}>}>
     */
    public function menus(?int $zone): array
    {
        $planner = app(BookingPlanner::class);
        $out = [];
        foreach (self::SLOTS as $slot) {
            $missing = [];
            $expected = 0;
            foreach ($this->servingKitchens($zone, BookingPlanner::today()) as $k) {
                // Waiting for a box, plus those who already have one today.
                $people = $planner->expected($k, $slot)->count() + Order::where('kitchen_id', $k->id)->whereDate('service_date', BookingPlanner::today())
                    ->where('meal_slot', $slot->value)->whereNotNull('customer_id')->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->count();
                if ($people === 0) {
                    continue;
                }
                $expected++;
                if (! CookDay::todayPost($k, $slot)) {
                    $missing[] = ['kitchen' => $k, 'people' => $people];
                }
            }
            $out[$slot->value] = ['label' => $slot->label(), 'expected' => $expected, 'sent' => $expected - count($missing), 'missing' => $missing];
        }

        return $out;
    }

    /** Dawat's share of a box: its fee, the cook's delivery cut and the delivery fee, less the area manager's pay. */
    public const INCOME_SQL = 'COALESCE(platform_fee_paisa,0) + COALESCE(cook_delivery_paisa,0) + COALESCE(delivery_fee_paisa,0) - COALESCE(shahidar_fee_paisa,0) - COALESCE(ops_head_fee_paisa,0) + COALESCE(offer_paisa,0)'; // F184; F211: less what Dawat lets the customer off

    /** @return array{collected: int, revenue: int, cash_held: int, cooks_due: int} paisa; cash and dues are for all zones */
    public function money(?int $zone, string $date): array
    {
        $areas = $this->areaIds($zone);
        $inZone = fn ($q) => $q->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)));
        $settlements = app(Settlements::class);

        return [
            'collected' => (int) Order::whereBetween('paid_at', self::dayUtc($date))->where('payment_method', '!=', 'cash_to_cook')->tap($inZone)
                ->sum(DB::raw(Order::TOTAL_SQL)),
            'revenue' => (int) $this->orders($zone, $date)->where('status', OrderStatus::Delivered)->where('payment_method', '!=', 'cash_to_cook')
                ->sum(DB::raw(self::INCOME_SQL)),
            'cash_held' => (int) $settlements->shahidarCash()->sum('cash'),
            'cooks_due' => (int) $settlements->cooksDue()->sum('payable'),
        ];
    }

    /** @return array{customers_off: int, cooks_off: int, boxes: int} */
    public function tomorrow(?int $zone): array
    {
        $date = now(DhakaTime::TZ)->addDay()->toDateString();

        return [
            'customers_off' => $this->customerQuery('customers_off_tomorrow', $zone, $date)->count(),
            'cooks_off' => $this->cooksOffTomorrow($zone)->count(),
            'boxes' => $this->expectedOn($date, $this->areaIds($zone))->count(),
        ];
    }

    /** Cooks with regular customers who said they will not cook tomorrow. @return Collection<int, Kitchen> */
    public function cooksOffTomorrow(?int $zone): Collection
    {
        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();

        return $this->cooksWithCustomers($zone)->reject(fn (Kitchen $k) => CookDay::serving($k, $tomorrow))->values();
    }

    /**
     * One pairing per box due on a day (a customer with lunch and dinner counts twice),
     * from cooks in these areas who are serving.
     *
     * @param  list<int>|null  $areas
     * @return Collection<int, Pairing>
     */
    public function expectedOn(string $date, ?array $areas): Collection
    {
        $planner = app(BookingPlanner::class);
        $kitchens = Kitchen::where('status', KitchenStatus::Approved)->whereIn('id', Pairing::open()->select('kitchen_id'))
            ->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas))->get()
            ->filter(fn (Kitchen $k) => CookDay::serving($k, $date));
        $out = collect();
        foreach ($kitchens as $k) {
            foreach (self::SLOTS as $slot) {
                $out = $out->merge($planner->expected($k, $slot, $date));
            }
        }

        return $out;
    }

    // ---------- zones table ----------

    /**
     * One row per zone with people, today's boxes and tomorrow's, plus its areas.
     *
     * @return list<array{key: int, name: string, row: array, areas: list<array>}>
     */
    public function zoneTable(string $date): array
    {
        $zoneOf = $this->zoneOfArea();
        $names = self::zones();
        $areaNames = Area::query()->pluck('name', 'id');
        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();

        $cooks = Kitchen::where('status', KitchenStatus::Approved)->get(['id', 'area_id', 'daily_plates', 'user_id']);
        $customers = Customer::where('status', CustomerStatus::Active)->pluck('area_id', 'id');
        // Owner (20 Dec): an all-areas manager is not counted in every zone — he has his own line.
        $managers = User::role(Roles::SHAHIDAR)->where('all_areas', false)->with('shahidarAreas:id')->get(['id']);
        $orders = Order::whereDate('service_date', $date)->with('kitchen:id,area_id')->get(['id', 'kitchen_id', 'status']);
        $planner = app(BookingPlanner::class);
        $boxesTomorrow = [];
        foreach ($this->cooksWithCustomers(null) as $k) {
            if (! CookDay::serving($k, $tomorrow)) {
                continue;
            }
            foreach (self::SLOTS as $slot) {
                $boxesTomorrow[$k->area_id] = ($boxesTomorrow[$k->area_id] ?? 0) + $planner->expected($k, $slot, $tomorrow)->count();
            }
        }

        $byArea = [];
        // Live has cooks and customers with no area: grouped keys then come back as "" — count them nowhere.
        $add = function (int|string|null $areaId, string $field, int $n = 1) use (&$byArea) {
            $areaId = (int) $areaId;
            if ($areaId) {
                $byArea[$areaId][$field] = ($byArea[$areaId][$field] ?? 0) + $n;
            }
        };
        foreach ($cooks as $k) {
            $add($k->area_id, 'cooks');
            $add($k->area_id, 'plates', $k->platesPerDay());
        }
        foreach ($customers as $areaId) {
            $add($areaId, 'customers');
        }
        foreach ($orders as $o) {
            $areaId = $o->kitchen?->area_id;
            if (in_array($o->status, [OrderStatus::Cancelled, OrderStatus::Failed], true)) {
                $add($areaId, 'cancelled');

                continue;
            }
            $add($areaId, 'today');
            $add($areaId, $o->status === OrderStatus::Delivered ? 'delivered' : 'left');
        }
        foreach ($boxesTomorrow as $areaId => $n) {
            $add($areaId, 'tomorrow', $n);
        }
        $booked = Kitchen::where('status', KitchenStatus::Approved)
            ->selectRaw('area_id, '.Kitchen::bookedPlatesSql(MealSlot::Lunch->value).' as l, '.Kitchen::bookedPlatesSql(MealSlot::Dinner->value).' as d')
            ->get()->groupBy('area_id')->map(fn ($g) => (int) max($g->sum('l'), $g->sum('d')));
        foreach ($booked as $areaId => $n) {
            $add($areaId, 'booked', $n);
        }

        $zones = [];
        foreach ($byArea as $areaId => $row) {
            $z = $zoneOf[$areaId] ?? -1;
            $zones[$z]['areas'][$areaId] = $row;
        }
        foreach ($managers as $m) {
            $mz = collect($m->shahidarAreas)->map(fn ($a) => $zoneOf[$a->id] ?? -1)->unique();
            foreach ($mz as $z) {
                $zones[$z]['managers'] = ($zones[$z]['managers'] ?? 0) + 1;
            }
        }

        $fields = ['cooks', 'customers', 'today', 'delivered', 'left', 'cancelled', 'tomorrow', 'plates', 'booked'];
        $out = [];
        foreach ($zones as $z => $data) {
            if (empty($data['areas'])) {
                continue;
            }
            $sum = array_fill_keys($fields, 0);
            $areas = [];
            foreach ($data['areas'] as $areaId => $row) {
                $row = array_merge(array_fill_keys($fields, 0), $row);
                foreach ($fields as $f) {
                    $sum[$f] += $row[$f];
                }
                $areas[] = ['id' => $areaId, 'name' => $areaNames[$areaId] ?? '—'] + $row;
            }
            usort($areas, fn ($a, $b) => [$b['customers'], $b['cooks']] <=> [$a['customers'], $a['cooks']]);
            $out[] = ['key' => $z, 'name' => $names[$z] ?? 'অন্য এলাকা', 'row' => $sum + ['managers' => $data['managers'] ?? 0], 'areas' => $areas];
        }
        usort($out, fn ($a, $b) => [$b['row']['customers'], $b['row']['cooks']] <=> [$a['row']['customers'], $a['row']['cooks']]);

        return $out;
    }

    // ---------- "এখনই দেখুন" ----------

    /** @return list<array{kind: string, title: string, detail: string, url: ?string}> */
    public function attention(?int $zone): array
    {
        $items = [];
        $areas = $this->areaIds($zone);
        $today = BookingPlanner::today();

        // One line per meal, so a busy morning does not flood the list.
        // F162: today's posts go up at menu_publish from last night's menus; any still missing need a call.
        if (Cutoffs::passed('menu_publish')) {
            foreach ($this->menus($zone) as $slot => $m) {
                $missing = collect($m['missing']);
                if ($missing->isEmpty()) {
                    continue;
                }
                $names = $missing->take(4)->map(fn ($r) => $r['kitchen']->display_name)->implode(', ').($missing->count() > 4 ? ' ও আরও '.Order::banglaDigits($missing->count() - 4).' জন' : '');
                $items[] = ['kind' => 'menu', 'title' => Order::banglaDigits($missing->count()).' জন গৃহিণীর আজ '.self::ofSlot($slot).' খাবার পোস্ট হয়নি',
                    'detail' => $names.' · '.Order::banglaDigits($missing->sum('people')).' জন গ্রাহক অপেক্ষায় · সকালের পোস্ট ছিল '.Cutoffs::clock('menu_publish'),
                    'url' => DashboardList::link('cooks_no_menu', $zone, null, $slot)];
            }
        }

        $late = Order::whereDate('service_date', $today)->where('status', OrderStatus::Booked)->whereNotNull('shahidar_id')
            ->where(fn ($q) => $q->whereNull('receive')->orWhere('receive', '!=', 'self'))->where('ready_at', '<=', now()->subMinutes(self::READY_WAIT_MINUTES))
            ->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)))
            ->with(['kitchen:id,display_name', 'shahidar:id,name'])->get();
        if ($late->count() > 3) {
            $items[] = ['kind' => 'late', 'title' => Order::banglaDigits($late->count()).'টা বক্স '.Order::banglaDigits(self::READY_WAIT_MINUTES).' মিনিটের বেশি রেডি, কেউ নিতে আসেনি',
                'detail' => $late->pluck('shahidar.name')->filter()->unique()->map(fn ($n) => 'এলাকা ম্যানেজার '.$n)->implode(', '), 'url' => DashboardList::link('boxes_late', $zone)];
            $late = collect();
        }
        foreach ($late as $o) {
            $items[] = ['kind' => 'late', 'title' => 'বক্স '.$o->code().' রেডি, কেউ নিতে আসেনি',
                'detail' => ($o->kitchen?->display_name ?? '').' · রেডি '.Order::banglaDigits((string) (int) $o->ready_at->diffInMinutes(now())).' মিনিট আগে · এলাকা ম্যানেজার '.($o->shahidar?->name ?? '—'),
                'url' => Links::order($o)];
        }

        $noCode = $this->orders($zone, $today)->where('status', OrderStatus::Delivered)->where('confirm_method', Delivery::BY_SHAHIDAR_TAP)->count();
        if ($noCode > 0) {
            $items[] = ['kind' => 'nocode', 'title' => 'আজ '.Order::banglaDigits($noCode).'টা বক্স কোড ছাড়া দেওয়া হয়েছে',
                'detail' => 'গ্রাহক সত্যি পেয়েছেন কিনা একবার ফোনে জেনে নিন।', 'url' => DashboardList::link('boxes_nocode', $zone)];
        }

        foreach (app(Settlements::class)->shahidarCash() as $row) {
            if ($row['cash'] >= self::CASH_ALERT_PAISA && ($areas === null || $row['shahidar']->all_areas || $row['shahidar']->shahidarAreas()->whereIn('areas.id', $areas)->exists())) {
                $items[] = ['kind' => 'cash', 'title' => $row['shahidar']->name.'-এর হাতে ৳'.Order::banglaDigits(number_format(intdiv($row['cash'], 100))),
                    'detail' => 'দাওয়াতকে বুঝিয়ে দেওয়ার কথা বলুন।', 'url' => rescue(fn () => Money::getUrl(), null, false)];
            }
        }

        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();
        foreach ($this->cooksOffTomorrow($zone) as $k) {
            $people = Pairing::open()->where('kitchen_id', $k->id)->count();
            $items[] = ['kind' => 'off', 'title' => $k->display_name.' কাল খাবার দেবেন না',
                'detail' => Order::banglaDigits($people).' জন নিয়মিত গ্রাহকের জন্য অন্য ব্যবস্থা লাগবে।', 'url' => Links::kitchen($k->id)];
        }

        return $items;
    }

    // ---------- trend ----------

    /** @return array{labels: list<string>, delivered: list<int>, customers: list<int>, cancelled: list<int>, revenue: list<int>} revenue in taka */
    public function trend(?int $zone, int $days): array
    {
        $areas = $this->areaIds($zone);
        $from = now(DhakaTime::TZ)->subDays($days - 1)->startOfDay();
        $orders = Order::where('service_date', '>=', $from->toDateString())
            ->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)))
            ->selectRaw('service_date, status, payment_method, '.self::INCOME_SQL.' as income')->get();
        $newCustomers = Customer::where('created_at', '>=', $from->copy()->utc())->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas))
            ->get(['created_at'])->countBy(fn ($c) => $c->created_at->timezone(DhakaTime::TZ)->toDateString());

        $out = ['labels' => [], 'delivered' => [], 'customers' => [], 'cancelled' => [], 'revenue' => []];
        for ($d = $from->copy(); $d->lte(now(DhakaTime::TZ)); $d->addDay()) {
            $date = $d->toDateString();
            $day = $orders->filter(fn ($o) => $o->service_date->toDateString() === $date);
            $done = $day->where('status', OrderStatus::Delivered);
            $out['labels'][] = Order::banglaDigits($d->format('j')).' '.self::month($d);
            $out['delivered'][] = $done->count();
            $out['cancelled'][] = $day->whereIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->count();
            $out['customers'][] = (int) ($newCustomers[$date] ?? 0);
            $out['revenue'][] = intdiv((int) $done->where('payment_method', '!=', 'cash_to_cook')->sum('income'), 100);
        }

        return $out;
    }

    // ---------- helpers ----------

    /** A Dhaka day as a UTC range, for timestamps (stored in UTC). @return array{0: Carbon, 1: Carbon} */
    public static function dayUtc(string $date): array
    {
        $d = Carbon::parse($date, DhakaTime::TZ);

        return [$d->copy()->startOfDay()->utc(), $d->copy()->endOfDay()->utc()];
    }

    /** "দুপুরের", "রাতের". */
    public static function ofSlot(string $slot): string
    {
        return ['breakfast' => 'সকালের', 'lunch' => 'দুপুরের', 'snack' => 'বিকেলের', 'dinner' => 'রাতের'][$slot] ?? $slot;
    }

    /** Short Bangla month name, e.g. "ডিসে". */
    public static function monthName(\DateTimeInterface $d): string
    {
        return self::month(Carbon::instance($d)->timezone(DhakaTime::TZ));
    }

    private static function month(Carbon $d): string
    {
        return ['জানু', 'ফেব্রু', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টে', 'অক্টো', 'নভে', 'ডিসে'][$d->month - 1];
    }

    /** Approved cooks with at least one open regular customer. @return Collection<int, Kitchen> */
    private function cooksWithCustomers(?int $zone): Collection
    {
        $areas = $this->areaIds($zone);

        return Kitchen::where('status', KitchenStatus::Approved)
            ->whereIn('id', Pairing::open()->select('kitchen_id'))
            ->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas))->get();
    }

    /** @return Collection<int, Kitchen> */
    private function servingKitchens(?int $zone, string $date): Collection
    {
        return $this->cooksWithCustomers($zone)->filter(fn (Kitchen $k) => CookDay::serving($k, $date))->values();
    }
}
