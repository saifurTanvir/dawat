<?php

namespace App\Services\Delivery;

use App\Models\Customer;
use App\Models\Kitchen;
use App\Services\Routing\RoadDistance;
use App\Support\Geo\GeoPoint;

/**
 * F180 (owner, 11 Dec): a box to a home (a regular customer at home, or a one-off order)
 * is a trip of its own on the same fare as an office trip (TripFare): base + km from the
 * cook's house to the door by the shortest road + one house, between min and max — so
 * at least ৳100 — shared by the box's plates. There is no "set out" button for these,
 * so the way to the cook counts nothing. Without a pin at either end, only the base,
 * the house and the floor count.
 */
class HomeTrips
{
    public function __construct(private readonly RoadDistance $roads) {}

    /** @return array{route_m: int, fare: int} */
    public function fare(?Kitchen $kitchen, ?GeoPoint $door, bool $exact = true): array
    {
        $from = $kitchen?->location;
        $route = 0;
        if ($from && $door) {
            $route = $exact
                ? $this->roads->matrix([$from, $door])[0][1]
                : (int) round($from->distanceTo($door) * (float) config('dawat.rounds.road_factor', 1.4));
        }
        $f = TripFare::fare(null, $route, 1);

        return ['route_m' => $route, 'fare' => $f['fare']];
    }

    /** What a box of this many plates pays for delivery (each plate's share rounded up). */
    public function fee(?Kitchen $kitchen, ?GeoPoint $door, int $plates, bool $exact = true): int
    {
        $plates = max(1, $plates);

        return TripFare::perPlate($this->fare($kitchen, $door, $exact)['fare'], $plates) * $plates;
    }

    /** A home customer's delivery per plate from their cook (or the given one). */
    public function perPlate(Customer $customer, ?Kitchen $kitchen = null): int
    {
        $kitchen ??= $customer->pairing?->kitchen;

        return TripFare::perPlate($this->fare($kitchen, $customer->location)['fare'], max(1, (int) $customer->plates));
    }
}
