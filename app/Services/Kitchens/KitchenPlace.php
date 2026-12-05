<?php

namespace App\Services\Kitchens;

use App\Models\Area;
use App\Models\Kitchen;
use App\Models\PinLink;
use App\Support\Geo\GeoPoint;

/**
 * F151 (owner, 5 Dec): a cook's area — and so her zone — comes from her pin,
 * not from a list. The nearest active area wins; a pin far past every area
 * still takes the nearest one, but an admin checks it under "পিন যাচাই বাকি".
 */
final class KitchenPlace
{
    /** @return array{area: ?Area, distance: ?int, far: bool} */
    public function nearest(GeoPoint $at): array
    {
        $best = null;
        $bestDistance = null;
        foreach (Area::active()->whereNotNull('center')->get() as $area) {
            $d = (int) round($area->center->distanceTo($at));
            if ($bestDistance === null || $d < $bestDistance) {
                [$best, $bestDistance] = [$area, $d];
            }
        }

        return [
            'area' => $best,
            'distance' => $bestDistance,
            'far' => $best !== null && $bestDistance > (int) $best->radius_m + PinLinks::SLACK_M,
        ];
    }

    /** Area id for a pin, or $fallback when there are no areas. */
    public function areaIdFor(?GeoPoint $at, ?int $fallback = null): ?int
    {
        return $at ? ($this->nearest($at)['area']?->id ?? $fallback) : $fallback;
    }

    /**
     * Puts the cook at a new pin. A first pin always saves (her area set from it); a
     * far one is also listed for an admin. Moving an existing pin goes the F68 way:
     * near — saved at once; far — waits for an admin.
     *
     * @return 'saved'|'review'
     */
    public function moveTo(Kitchen $kitchen, GeoPoint $at, string $mode = 'map', ?int $accuracy = null): string
    {
        if ($kitchen->location !== null) {
            return app(PinLinks::class)->submit(PinLink::forKitchen($kitchen), $at, $mode, $accuracy);
        }

        $near = $this->nearest($at);
        $kitchen->location = $at;
        $kitchen->area_id = $near['area']?->id ?? $kitchen->area_id;
        $kitchen->save();
        if ($near['far']) {
            PinLink::forKitchen($kitchen)->forceFill([
                'submitted_location' => $at, 'mode' => $mode, 'accuracy_m' => $accuracy, 'distance_m' => $near['distance'],
                'flagged' => true, 'submitted_at' => now(), 'review' => null, 'reviewed_at' => null, 'reviewed_by' => null,
            ])->save();
        }

        return 'saved';
    }
}
