<?php

namespace App\Services\Shahidars;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Delivery\FirstVisitPin;
use App\Support\BnDate;
use App\Support\Geo\GeoPoint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * F259 (owner, 30 Dec): "ম্যাপ সেটআপ" — the area manager stands at a customer's or a cook's house
 * and puts its pin there from his phone's GPS, after confirming. The list says only whether a pin
 * is set, never where. Who he may set: his own people (open pairings) and anyone in an area he serves.
 */
final class MapSetup
{
    /** GPS worse than this is refused — he is asked to try again in the open (as F206). */
    public const MAX_ACCURACY_M = FirstVisitPin::MAX_ACCURACY_M;

    /** @return array{customers: list<array>, kitchens: list<array>} */
    public function list(User $me, ?string $search = null): array
    {
        $search = trim((string) $search);
        $mineC = Pairing::open()->where('shahidar_id', $me->id)->pluck('customer_id')->all();
        $mineK = Pairing::open()->where('shahidar_id', $me->id)->pluck('kitchen_id')->unique()->all();

        $customers = $this->customers($me)->with(['user', 'area', 'company'])
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('name', 'like', "%$search%")->orWhere('phone', 'like', "%$search%")))
            ->limit(200)->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->user?->name ?: 'গ্রাহক',
                'phone' => $c->user?->phone,
                'area' => $c->area?->name,
                'address' => $c->address,
                'office' => $c->company?->name,
                'mine' => in_array($c->id, $mineC, true),
                'has_pin' => $c->location !== null,
                'pin_set' => $c->location_set_at ? BnDate::day($c->location_set_at) : null,
            ]);
        $kitchens = $this->kitchens($me)->with(['user', 'area'])
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('display_name', 'like', "%$search%")
                ->orWhereHas('user', fn (Builder $u) => $u->where('name', 'like', "%$search%")->orWhere('phone', 'like', "%$search%"))))
            ->limit(200)->get()
            ->map(fn (Kitchen $k) => [
                'id' => $k->id,
                'name' => $k->display_name,
                'owner' => $k->user?->name,
                'phone' => $k->user?->phone,
                'area' => $k->area?->name,
                'mine' => in_array($k->id, $mineK, true),
                'has_pin' => $k->location !== null,
                'pin_set' => $k->location_set_at ? BnDate::day($k->location_set_at) : null,
            ]);
        // His own first, then those with no pin yet.
        $order = fn ($rows) => $rows->sortBy(fn (array $r) => [$r['mine'] ? 0 : 1, $r['has_pin'] ? 1 : 0, $r['name']])->take(60)->values()->all();

        return ['customers' => $order($customers), 'kitchens' => $order($kitchens)];
    }

    public function mayCustomer(User $me, Customer $customer): bool
    {
        return $this->customers($me)->whereKey($customer->id)->exists();
    }

    public function mayKitchen(User $me, Kitchen $kitchen): bool
    {
        return $this->kitchens($me)->whereKey($kitchen->id)->exists();
    }

    /** Puts the pin where he stands (his phone's GPS), noting who and when — the same as a first visit (F206). */
    public function set(User $me, Model $place, GeoPoint $at): void
    {
        $place->forceFill(['location' => $at, 'location_set_by' => $me->id, 'location_set_at' => now()])->save();
    }

    private function customers(User $me): Builder
    {
        $mine = Pairing::open()->where('shahidar_id', $me->id)->select('customer_id');

        return Customer::query()->where('status', '!=', CustomerStatus::Stopped->value)
            ->where(fn (Builder $q) => $q->whereIn('id', $mine)
                ->when(! $me->all_areas, fn (Builder $w) => $w->orWhereIn('area_id', $me->shahidarAreas()->select('areas.id')), fn (Builder $w) => $w->orWhereRaw('1 = 1')));
    }

    private function kitchens(User $me): Builder
    {
        $mine = Pairing::open()->where('shahidar_id', $me->id)->select('kitchen_id');

        return Kitchen::query()->whereIn('status', [KitchenStatus::Approved->value, KitchenStatus::Pending->value])
            ->where(fn (Builder $q) => $q->whereIn('id', $mine)
                ->when(! $me->all_areas, fn (Builder $w) => $w->orWhereIn('area_id', $me->shahidarAreas()->select('areas.id')), fn (Builder $w) => $w->orWhereRaw('1 = 1')));
    }
}
