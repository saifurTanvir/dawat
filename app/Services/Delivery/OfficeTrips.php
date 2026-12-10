<?php

namespace App\Services\Delivery;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\RoundStop;
use App\Models\TripFare as TripFareRow;
use App\Services\Routing\RoadDistance;
use App\Services\Routing\RouteOrder;
use App\Support\Geo\GeoPoint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * F179 (owner, 10 Dec): an office's boxes travel in trips of at most N plates, the
 * cooks near each other together (one drop per trip; the office keeps one code).
 * A trip's fare (TripFare) is split over its plates: an estimate while booked —
 * counting the rider's way to the first cook at its most — and the real fare when
 * the boxes are handed over at the office.
 *
 * Detours are never paid: the distance is the shortest road between fixed pins
 * (where he set out, each cook's house, the office), never the way he rode; and it
 * is the shorter of the order he went in and the best order.
 */
class OfficeTrips
{
    /** Boxes that can still move to another trip, and whose plates count. */
    private const OPEN = [OrderStatus::Booked, OrderStatus::Asking];

    public function __construct(private readonly RoadDistance $roads) {}

    /* ---------- trips ---------- */

    /**
     * Puts the office's not-yet-collected boxes for this meal into trips and stamps each
     * box's estimated delivery. Trips already on their way stay as they are.
     */
    public function refresh(Company $company, string $date, MealSlot $slot): void
    {
        DB::transaction(function () use ($company, $date, $slot) {
            $drops = OfficeDrop::where('company_id', $company->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)
                ->orderBy('trip')->lockForUpdate()->get();
            if ($drops->isEmpty()) {
                return;
            }
            $frozen = $drops->filter(fn (OfficeDrop $d) => self::moving($d));
            $free = $drops->diff($frozen)->values();
            $orders = Order::whereIn('office_drop_id', $free->pluck('id'))->whereIn('status', self::OPEN)->with('kitchen')->get();

            $groups = $this->group($orders->groupBy('kitchen_id')->map(fn (Collection $o) => [
                'kitchen' => $o->first()->kitchen, 'plates' => (int) $o->sum('plates'),
            ])->values()->all(), $company->location);

            $code = $drops->firstWhere('code_hash', '!=', null)?->code_hash;
            $nextTrip = (int) $drops->max('trip');
            foreach ($groups as $i => $kitchenIds) {
                $drop = $free[$i] ?? OfficeDrop::create([
                    'company_id' => $company->id, 'service_date' => $date, 'meal_slot' => $slot->value,
                    'trip' => ++$nextTrip, 'code_hash' => $code,
                ]);
                Order::whereIn('id', $orders->whereIn('kitchen_id', $kitchenIds)->pluck('id'))->where('office_drop_id', '!=', $drop->id)
                    ->update(['office_drop_id' => $drop->id, 'drop_row' => null, 'drop_col' => null]);
                $free[$i] = $drop;
            }
            // A trip left with nothing (boxes moved or cancelled) goes, unless something happened on it.
            foreach ($free->slice(count($groups)) as $drop) {
                if (! $drop->orders()->exists()) {
                    RoundStop::where('office_drop_id', $drop->id)->whereNull('started_at')->delete();
                    if (! $drop->stops()->exists() && ! $drop->stickers()->exists()) {
                        $drop->delete();
                    }
                }
            }
            foreach ($free->take(count($groups)) as $drop) {
                $this->stampEstimate($drop);
            }
        });
    }

    /** Something already happened on this trip: a box picked up or handed over, or the round begun. */
    public static function moving(OfficeDrop $drop): bool
    {
        return $drop->orders()->whereIn('status', [OrderStatus::PickedUp, OrderStatus::Delivered])->exists()
            || $drop->stops()->whereNotNull('started_at')->exists();
    }

    /**
     * Splits cooks into trips of at most trip_plates: going round the office, so that
     * cooks in the same direction share a trip; a cook is never split.
     *
     * @param  list<array{kitchen: Kitchen, plates: int}>  $cooks
     * @return list<list<int>> kitchen ids per trip
     */
    public function group(array $cooks, ?GeoPoint $office): array
    {
        if ($cooks === []) {
            return [];
        }
        $limit = TripFare::get('trip_plates');
        if (array_sum(array_column($cooks, 'plates')) <= $limit) {
            return [array_map(fn ($c) => $c['kitchen']->id, $cooks)];
        }
        $pinned = array_values(array_filter($cooks, fn ($c) => $office && $c['kitchen']->location));
        $loose = array_values(array_filter($cooks, fn ($c) => ! ($office && $c['kitchen']->location)));
        foreach ($pinned as &$c) {
            $p = $c['kitchen']->location;
            $c['angle'] = atan2($p->lat - $office->lat, $p->lng - $office->lng);
        }
        unset($c);
        usort($pinned, fn ($a, $b) => $a['angle'] <=> $b['angle'] ?: $a['kitchen']->id <=> $b['kitchen']->id);
        // Start the sweep after the widest empty direction, so one cluster is not cut in two.
        if (count($pinned) > 1) {
            $gap = -1;
            $at = 0;
            foreach ($pinned as $i => $c) {
                $next = $pinned[($i + 1) % count($pinned)]['angle'] + ($i + 1 === count($pinned) ? 2 * M_PI : 0);
                if ($next - $c['angle'] > $gap) {
                    $gap = $next - $c['angle'];
                    $at = ($i + 1) % count($pinned);
                }
            }
            $pinned = [...array_slice($pinned, $at), ...array_slice($pinned, 0, $at)];
        }

        $trips = [];
        $cur = [];
        $sum = 0;
        foreach ([...$pinned, ...$loose] as $c) {
            if ($cur !== [] && $sum + $c['plates'] > $limit) {
                $trips[] = $cur;
                $cur = [];
                $sum = 0;
            }
            $cur[] = $c['kitchen']->id;
            $sum += $c['plates'];
        }
        $trips[] = $cur;

        return $trips;
    }

    /* ---------- distance and fare ---------- */

    /**
     * The trip's road distance: rider's start → cooks → office. Cooks without a pin are
     * not measured. The shorter of the order he went in and the best order is taken.
     *
     * @param  list<Kitchen>  $cooks  in the order he collected them
     * @return array{first_leg_m: ?int, route_m: int, stops: int, order: list<int>, source: string, unpinned: int}
     */
    public function distance(?GeoPoint $start, array $cooks, ?GeoPoint $office, ?int $assumeFirstLeg = null): array
    {
        $pins = array_values(array_filter($cooks, fn (Kitchen $k) => $k->location !== null));
        $n = count($pins);
        $base = ['stops' => count($cooks), 'unpinned' => count($cooks) - $n];
        if ($n === 0) {
            return ['first_leg_m' => $start ? 0 : null, 'route_m' => 0, 'order' => [], 'source' => 'none'] + $base;
        }
        $points = array_map(fn (Kitchen $k) => $k->location, $pins);
        $o = $office ? count($points) : null;
        if ($office) {
            $points[] = $office;
        }
        $s = $start ? count($points) : null;
        if ($start) {
            $points[] = $start;
        }
        $m = $this->roads->matrix($points);
        $cap = TripFare::get('first_leg_max_m');

        $travel = [];
        $fromStart = [];
        $toEnd = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $travel[$i][$j] = $m[$i][$j];
            }
            $fromStart[$i] = $s !== null ? min($cap, $m[$s][$i]) : 0;
            $toEnd[$i] = $o !== null ? $m[$i][$o] : 0;
        }
        $cost = function (array $order) use ($travel, $fromStart, $toEnd): array {
            $route = 0;
            for ($k = 1; $k < count($order); $k++) {
                $route += $travel[$order[$k - 1]][$order[$k]];
            }
            $route += $toEnd[$order[count($order) - 1]];

            return [$fromStart[$order[0]], $route];
        };
        $went = range(0, $n - 1);
        $best = RouteOrder::best($travel, $fromStart, $toEnd, array_fill(0, $n, 0), 0, 0);
        [$f1, $r1] = $cost($went);
        [$f2, $r2] = $cost($best);
        [$first, $route, $order] = $f2 + $r2 < $f1 + $r1 ? [$f2, $r2, $best] : [$f1, $r1, $went];

        return [
            'first_leg_m' => $assumeFirstLeg ?? ($start ? $first : null),
            'route_m' => $route,
            'order' => array_map(fn ($i) => $pins[$i]->id, $order),
            'source' => $this->roads->lastSource,
        ] + $base;
    }

    /** The estimate for a trip: its cooks and plates now, the rider's way to the first cook at its most. */
    public function estimate(OfficeDrop $drop): array
    {
        $orders = $drop->orders()->whereIn('status', [...self::OPEN, OrderStatus::PickedUp, OrderStatus::Delivered])->with('kitchen')->get();

        return $this->estimateFor($orders->groupBy('kitchen_id')->map(fn ($o) => $o->first()->kitchen)->values()->all(), (int) $orders->sum('plates'), $drop->company?->location);
    }

    /** @param list<Kitchen> $cooks */
    private function estimateFor(array $cooks, int $plates, ?GeoPoint $office): array
    {
        $d = $this->distance(null, $cooks, $office, TripFare::get('first_leg_max_m'));
        $fare = TripFare::fare($d['first_leg_m'], $d['route_m'], $d['stops']);

        return $fare + ['plates' => $plates, 'per_plate' => TripFare::perPlate($fare['fare'], $plates), 'source' => $d['source']];
    }

    /** Booked boxes carry the trip's estimated share until it is handed over. */
    public function stampEstimate(OfficeDrop $drop): void
    {
        $e = $this->estimate($drop);
        if ($e['plates'] < 1) {
            return;
        }
        foreach ($drop->orders()->whereIn('status', self::OPEN)->whereNull('paid_at')->whereNull('bill_id')->get() as $order) {
            $fee = $e['per_plate'] * max(1, (int) $order->plates);
            if ($order->delivery_fee_paisa !== $fee) {
                $order->forceFill(['delivery_fee_paisa' => $fee])->save();
            }
        }
    }

    /**
     * At the office: the boxes handed over now, trip by trip (one per area manager), get
     * the real fare. Called before they are marked delivered, so the rider's pay and the
     * customer's bill use it.
     *
     * @param  Collection<int, Order>  $orders  the drop's picked-up boxes
     */
    public function settle(OfficeDrop $drop, Collection $orders): void
    {
        foreach ($orders->groupBy('shahidar_id') as $shahidarId => $boxes) {
            $boxes->loadMissing('kitchen');
            $stops = RoundStop::where('office_drop_id', $drop->id)->where('shahidar_id', $shahidarId)->where('kind', 'pickup')->get();
            $begun = $stops->whereNotNull('started_at')->sortBy('started_at')->first();
            $start = $begun && $begun->start_lat !== null ? GeoPoint::make((float) $begun->start_lat, (float) $begun->start_lng) : null;
            // The order he collected them in.
            $cooks = $boxes->groupBy('kitchen_id')
                ->sortBy(fn (Collection $b) => [$b->min('picked_at')?->getTimestamp() ?? PHP_INT_MAX, $b->first()->kitchen_id])
                ->map(fn (Collection $b) => $b->first()->kitchen)->values()->all();
            $d = $this->distance($start, $cooks, $drop->company?->location);
            $fare = TripFare::fare($d['first_leg_m'], $d['route_m'], $d['stops']);
            $plates = (int) $boxes->sum('plates');
            $per = TripFare::perPlate($fare['fare'], $plates);
            foreach ($boxes as $order) {
                if ($order->paid_at === null && $order->bill_id === null) {
                    $order->forceFill(['delivery_fee_paisa' => $per * max(1, (int) $order->plates)])->save();
                }
            }
            TripFareRow::create([
                'office_drop_id' => $drop->id, 'shahidar_id' => $shahidarId ?: null, 'plates' => $plates, 'stops' => $d['stops'],
                'first_leg_m' => $d['first_leg_m'], 'route_m' => $d['route_m'], 'raw_paisa' => $fare['raw'], 'fare_paisa' => $fare['fare'],
                'per_plate_paisa' => $per, 'distance_source' => $d['source'],
                'detail' => ['order' => $d['order'], 'unpinned' => $d['unpinned'], 'start_known' => $start !== null, 'office_pin' => $drop->company?->location !== null],
            ]);
        }
    }

    /* ---------- the night before ---------- */

    /**
     * What a customer's delivery per plate will likely be on that day: the office's
     * expected customers split into trips as above, this customer's trip estimated.
     * Null for a customer not in an office (the area's charge stands).
     */
    public function forecast(Customer $customer, string $date, MealSlot $slot): ?int
    {
        $company = $customer->company;
        if (! $company || ! $company->is_active) {
            return null;
        }

        $trips = Cache::remember("office-trips:{$company->id}:{$date}:{$slot->value}", now()->addMinutes(10), function () use ($company, $date, $slot) {
            $skip = MealChoice::whereDate('service_date', $date)->where('meal_slot', $slot->value)->whereIn('choice', ['skip', 'change', 'pick'])->pluck('customer_id')->all();
            $extra = MealChoice::whereDate('service_date', $date)->where('meal_slot', $slot->value)->where('choice', 'extra')->pluck('customer_id')->all();
            $pairings = Pairing::open()->whereHas('customer', fn ($q) => $q->where('company_id', $company->id)->where('status', 'active'))
                ->with(['customer', 'kitchen'])->get()
                ->filter(fn (Pairing $p) => ! in_array($p->customer_id, $skip, true)
                    && (in_array($p->customer_id, $extra, true) || (in_array($slot->value, $p->customer->meal_slots ?? [], true) && $p->customer->takesOn($date))));
            $cooks = $pairings->groupBy('kitchen_id')->map(fn (Collection $p) => ['kitchen' => $p->first()->kitchen, 'plates' => (int) $p->sum(fn ($x) => $x->customer->plates)])->values()->all();
            $out = [];
            foreach ($this->group($cooks, $company->location) as $ids) {
                $mine = array_values(array_filter($cooks, fn ($c) => in_array($c['kitchen']->id, $ids, true)));
                $e = $this->estimateFor(array_column($mine, 'kitchen'), (int) array_sum(array_column($mine, 'plates')), $company->location);
                foreach ($ids as $id) {
                    $out[$id] = $e['per_plate'];
                }
            }

            return $out;
        });
        $kitchenId = $customer->pairing?->kitchen_id;

        return $kitchenId && isset($trips[$kitchenId]) ? $trips[$kitchenId] : null;
    }

    public static function forget(Company $company, string $date, MealSlot $slot): void
    {
        Cache::forget("office-trips:{$company->id}:{$date}:{$slot->value}");
    }

    /** For the admin: a trip's distances and fare in words. */
    public static function describe(TripFareRow $row): string
    {
        $km = fn (?int $m) => Order::banglaDigits(number_format(($m ?? 0) / 1000, 1));
        $tk = fn (int $p) => '৳'.Order::banglaDigits((string) intdiv($p, 100));

        return 'প্রথম অংশ '.($row->first_leg_m === null ? 'জানা নেই (০)' : $km($row->first_leg_m).' কিমি')
            .' + পথ '.$km($row->route_m).' কিমি, '.Order::banglaDigits((string) $row->stops).' বাড়ি → '.$tk($row->fare_paisa)
            .' ÷ '.Order::banglaDigits((string) $row->plates).' প্লেট = '.$tk($row->per_plate_paisa);
    }
}
