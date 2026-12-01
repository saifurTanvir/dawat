<?php

namespace App\Services\Routing;

use App\Support\Geo\GeoPoint;

/**
 * F132: how long it takes to get from one point to another on the area
 * manager's way (bicycle / motorbike / walking). Seconds, not metres.
 */
interface TravelTimes
{
    /**
     * @param  list<GeoPoint>  $points
     * @return list<list<int>> seconds from point i to point j
     */
    public function matrix(array $points): array;

    /** Short name for logs and the admin view: "straight" or "osrm". */
    public function name(): string;
}
