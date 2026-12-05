<?php

namespace App\Services\Admin;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Filament\Pages\Money;
use App\Filament\Resources\Orders\OrderResource;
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

    /** @return array{cooks: int, cooks_pending: int, cooks_new: int, customers: int, customers_waiting: int, customers_paused: int, customers_new: int, managers: int, managers_today: int, zones_live: int} */
    public function people(?int $zone, string $date): array
    {
        $areas = $this->areaIds($zone);
        $weekAgo = now()->subDays(7);
        $kitchens = Kitchen::query()->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas));
        $customers = Customer::query()->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas));
        $managers = User::role(Roles::SHAHIDAR)->when($areas !== null, fn ($q) => $q->whereHas('shahidarAreas', fn ($a) => $a->whereIn('areas.id', $areas)));
        $pausedToday = CustomerPause::covering($date)->pluck('customer_id')->unique();

        $liveZones = collect($this->zoneOfArea())->only(
            Kitchen::where('status', KitchenStatus::Approved)->pluck('area_id')
                ->merge(Customer::where('status', CustomerStatus::Active)->pluck('area_id'))->filter()->unique()->all()
        )->unique()->count();

        return [
            'cooks' => (clone $kitchens)->where('status', KitchenStatus::Approved)->count(),
            'cooks_pending' => (clone $kitchens)->where('status', KitchenStatus::Pending)->count(),
            'cooks_new' => (clone $kitchens)->where('status', KitchenStatus::Approved)->where('approved_at', '>=', $weekAgo)->count(),
            'customers' => (clone $customers)->where('status', CustomerStatus::Active)->count(),
            'customers_waiting' => (clone $customers)->where('status', CustomerStatus::Waiting)->count(),
            'customers_paused' => (clone $customers)->where('status', CustomerStatus::Active)->whereIn('id', $pausedToday)->count(),
            'customers_new' => (clone $customers)->where('created_at', '>=', $weekAgo)->count(),
            'managers' => (clone $managers)->count(),
            'managers_today' => $this->orders($zone, $date)->whereNotNull('shahidar_id')->distinct()->count('shahidar_id'),
            'zones_live' => $zone === null ? $liveZones : 1,
        ];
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
    public const INCOME_SQL = 'COALESCE(platform_fee_paisa,0) + COALESCE(cook_delivery_paisa,0) + COALESCE(delivery_fee_paisa,0) - COALESCE(shahidar_fee_paisa,0)';

    /** @return array{collected: int, revenue: int, cash_held: int, cooks_due: int} paisa; cash and dues are for all zones */
    public function money(?int $zone, string $date): array
    {
        $areas = $this->areaIds($zone);
        $inZone = fn ($q) => $q->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)));
        $settlements = app(Settlements::class);

        return [
            'collected' => (int) Order::whereBetween('paid_at', self::dayUtc($date))->where('payment_method', '!=', 'cash_to_cook')->tap($inZone)
                ->sum(DB::raw('food_paisa + delivery_fee_paisa')),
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
        $areas = $this->areaIds($zone);
        $active = Customer::where('status', CustomerStatus::Active)->when($areas !== null, fn ($q) => $q->whereIn('area_id', $areas))->pluck('id');
        $off = MealChoice::whereDate('service_date', $date)->where('choice', 'skip')->whereIn('customer_id', $active)->pluck('customer_id')
            ->merge(CustomerPause::covering($date)->whereIn('customer_id', $active)->pluck('customer_id'))->unique();
        $cooksOff = $this->cooksWithCustomers($zone)->reject(fn (Kitchen $k) => CookDay::serving($k, $date));

        return [
            'customers_off' => $off->count(),
            'cooks_off' => $cooksOff->count(),
            'boxes' => $this->boxesOn($zone, $date),
        ];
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
        $managers = User::role(Roles::SHAHIDAR)->with('shahidarAreas:id')->get(['id']);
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
        $add = function (?int $areaId, string $field, int $n = 1) use (&$byArea) {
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
                $areas[] = ['name' => $areaNames[$areaId] ?? '—'] + $row;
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
        if (Cutoffs::passed('menu_until')) {
            foreach ($this->menus($zone) as $slot => $m) {
                $missing = collect($m['missing']);
                if ($missing->isEmpty()) {
                    continue;
                }
                $names = $missing->take(4)->map(fn ($r) => $r['kitchen']->display_name)->implode(', ').($missing->count() > 4 ? ' ও আরও '.Order::banglaDigits($missing->count() - 4).' জন' : '');
                $items[] = ['kind' => 'menu', 'title' => Order::banglaDigits($missing->count()).' জন গৃহিণী '.self::ofSlot($slot).' রান্নার কথা জানাননি',
                    'detail' => $names.' · '.Order::banglaDigits($missing->sum('people')).' জন গ্রাহক অপেক্ষায় · শেষ সময় ছিল '.Cutoffs::clock('menu_until'),
                    'url' => $missing->count() === 1 ? Links::kitchen($missing->first()['kitchen']->id) : null];
            }
        }

        $late = Order::whereDate('service_date', $today)->where('status', OrderStatus::Booked)->whereNotNull('shahidar_id')
            ->where(fn ($q) => $q->whereNull('receive')->orWhere('receive', '!=', 'self'))->where('ready_at', '<=', now()->subMinutes(self::READY_WAIT_MINUTES))
            ->when($areas !== null, fn ($q) => $q->whereHas('kitchen', fn ($k) => $k->whereIn('area_id', $areas)))
            ->with(['kitchen:id,display_name', 'shahidar:id,name'])->get();
        if ($late->count() > 3) {
            $items[] = ['kind' => 'late', 'title' => Order::banglaDigits($late->count()).'টা বক্স '.Order::banglaDigits(self::READY_WAIT_MINUTES).' মিনিটের বেশি রেডি, কেউ নিতে আসেনি',
                'detail' => $late->pluck('shahidar.name')->filter()->unique()->map(fn ($n) => 'এলাকা ম্যানেজার '.$n)->implode(', '), 'url' => null];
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
                'detail' => 'গ্রাহক সত্যি পেয়েছেন কিনা একবার ফোনে জেনে নিন।', 'url' => rescue(fn () => OrderResource::getUrl('index'), null, false)];
        }

        foreach (app(Settlements::class)->shahidarCash() as $row) {
            if ($row['cash'] >= self::CASH_ALERT_PAISA && ($areas === null || $row['shahidar']->shahidarAreas()->whereIn('areas.id', $areas)->exists())) {
                $items[] = ['kind' => 'cash', 'title' => $row['shahidar']->name.'-এর হাতে ৳'.Order::banglaDigits(number_format(intdiv($row['cash'], 100))),
                    'detail' => 'দাওয়াতকে বুঝিয়ে দেওয়ার কথা বলুন।', 'url' => rescue(fn () => Money::getUrl(), null, false)];
            }
        }

        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();
        foreach ($this->cooksWithCustomers($zone)->reject(fn (Kitchen $k) => CookDay::serving($k, $tomorrow)) as $k) {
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

    private function boxesOn(?int $zone, string $date): int
    {
        $planner = app(BookingPlanner::class);
        $n = 0;
        foreach ($this->servingKitchens($zone, $date) as $k) {
            foreach (self::SLOTS as $slot) {
                $n += $planner->expected($k, $slot, $date)->count();
            }
        }

        return $n;
    }
}
