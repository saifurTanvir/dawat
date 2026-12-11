<?php

namespace App\Services\Delivery;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F184 (owner, 11 Dec): the Operation Head's list — every trip of a day (an office trip, or
 * a box to a home) with its delivery man, which she sets or confirms. A trip she sets is
 * hers: each of its boxes delivered earns her a share (OpsHeadPay).
 */
class Dispatch
{
    public function __construct(private readonly OfficeReceivers $receivers) {}

    /** @return list<array<string, mixed>> */
    public function trips(string $date, ?MealSlot $slot = null): array
    {
        $orders = Order::query()->whereDate('service_date', $date)
            ->when($slot, fn ($q) => $q->where('meal_slot', $slot->value))
            ->whereIn('status', [OrderStatus::Asking, OrderStatus::Booked, OrderStatus::PickedUp])
            ->with(['kitchen.area', 'customer.user', 'buyer', 'shahidar', 'opsHead', 'officeDrop.company.area'])
            ->orderBy('meal_slot')->orderBy('id')->get();

        $office = $orders->whereNotNull('office_drop_id')->groupBy('office_drop_id')->map(function (Collection $boxes) {
            /** @var OfficeDrop $drop */
            $drop = $boxes->first()->officeDrop;

            return $this->row('office:'.$drop->id, $boxes, $drop->company?->name.' · ট্রিপ '.Order::banglaDigits((string) $drop->trip),
                $drop->company?->area_id, $drop->company?->area?->name, OfficeTrips::moving($drop));
        });
        $home = $orders->whereNull('office_drop_id')->map(fn (Order $o) => $this->row('order:'.$o->id, collect([$o]),
            ($o->recipient()?->name ?: 'বাসার বক্স').' · বাসা', $o->kitchen?->area_id, $o->kitchen?->area?->name, $o->status === OrderStatus::PickedUp));

        return $office->values()->concat($home->values())
            ->sortBy(fn (array $t) => [$t['confirmed'] ? 1 : 0, $t['meal'], $t['label']])->values()->all();
    }

    /** @param Collection<int, Order> $boxes */
    private function row(string $key, Collection $boxes, string $label, ?int $areaId, ?string $area, bool $moving): array
    {
        $first = $boxes->first();
        $riders = $boxes->pluck('shahidar_id')->filter()->unique();

        return [
            'key' => $key,
            'label' => $label,
            'area' => $area,
            'meal' => $first->meal_slot->label(),
            'plates' => (int) $boxes->sum('plates'),
            'boxes' => $boxes->count(),
            'delivery_paisa' => (int) $boxes->sum('delivery_fee_paisa'),
            'rider_id' => $riders->count() === 1 ? (int) $riders->first() : null,
            'rider' => $riders->count() > 1 ? 'একাধিক' : $first->shahidar?->name,
            'confirmed' => $boxes->every(fn (Order $o) => $o->ops_head_id !== null),
            'by' => $first->opsHead?->name,
            'moving' => $moving,
            'riders' => $areaId ? self::ridersOf($areaId) : [],
        ];
    }

    /** @return array<int, string> */
    public static function ridersOf(int $areaId): array
    {
        return User::role(Roles::SHAHIDAR)->whereHas('shahidarAreas', fn ($q) => $q->whereKey($areaId))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Sets (or confirms) a trip's delivery man. Returns how many boxes. */
    public function assign(User $by, string $key, int $riderId): int
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, null);
        $rider = User::find($riderId);
        if (! $rider) {
            throw ValidationException::withMessages(['rider' => 'ডেলিভারি ম্যান বাছুন।']);
        }
        $mine = $by->canUseFeature('dispatch') && ! $by->isAdmin(); // admins set trips without earning

        return DB::transaction(function () use ($kind, $id, $rider, $by, $mine) {
            if ($kind === 'office') {
                $drop = OfficeDrop::with('company')->findOrFail((int) $id);
                $this->receivers->rider($drop, $rider); // checks the area and that it hasn't left
                $ids = Order::where('office_drop_id', $drop->id)->whereIn('status', [OrderStatus::Asking, OrderStatus::Booked])->pluck('id');
            } elseif ($kind === 'order') {
                $order = Order::with('kitchen')->findOrFail((int) $id);
                if (! in_array($order->status, [OrderStatus::Asking, OrderStatus::Booked], true) || $order->office_drop_id) {
                    throw ValidationException::withMessages(['rider' => 'এই বক্স রওনা হয়ে গেছে, এখন বদলানো যাবে না।']);
                }
                if (! $rider->isShahidar() || ! $rider->shahidarAreas()->whereKey($order->kitchen?->area_id)->exists()) {
                    throw ValidationException::withMessages(['rider' => 'উনি এই এলাকার ডেলিভারি ম্যান নন।']);
                }
                $order->forceFill(['shahidar_id' => $rider->id])->save();
                $ids = collect([$order->id]);
            } else {
                throw ValidationException::withMessages(['rider' => 'ট্রিপটা পাওয়া যায়নি।']);
            }
            Order::whereIn('id', $ids)->update(['ops_head_id' => $mine ? $by->id : null, 'dispatched_at' => now()]);

            return $ids->count();
        });
    }
}
