<?php

namespace App\Services\Regular;

use App\Enums\KitchenStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Collection;

/**
 * F55: which cook and shahidar to pair a regular customer with.
 *
 * A cook is "free" when she is approved and, in each meal the customer takes, the
 * plates already promised to her regular customers plus theirs fit in the plates
 * set for her (F129: default 1, the admin can set more). Free cooks are ranked nearest first, from the customer's home
 * pin, or from the middle of their area when there is no pin. Admin-only:
 * distances are shown rounded and no coordinates leave the server.
 */
class PairingSuggester
{
    /** Where distances are measured from, and whether it is only the area's middle. */
    public function origin(Customer $customer): array
    {
        if ($customer->location) {
            return [$customer->location, false];
        }

        return [$customer->area?->center, true];
    }

    /**
     * Free cooks for this customer, nearest first. The customer's own cook counts as free for them.
     *
     * @return Collection<int, array{kitchen: Kitchen, distance_m: ?int}>
     */
    public function freeCooks(Customer $customer): Collection
    {
        [$from] = $this->origin($customer);

        $currentId = $customer->pairing?->kitchen_id;

        return Kitchen::query()
            ->where('status', KitchenStatus::Approved)
            // F129: only cooks with room for this customer's plates; their current cook stays listed.
            ->where(fn ($query) => $query
                ->whereRaw(Kitchen::hasRoomSql($customer))
                ->when($currentId, fn ($query) => $query->orWhereKey($currentId)))
            ->with('area')
            ->withCount(['pairings as office_load' => fn ($query) => $customer->company_id
                ? $query->whereHas('customer', fn ($c) => $c->where('company_id', $customer->company_id))
                : $query->whereRaw('1 = 0')])
            ->get()
            ->map(fn (Kitchen $kitchen) => [
                'kitchen' => $kitchen,
                'distance_m' => $from && $kitchen->location ? (int) round($kitchen->location->distanceTo($from)) : null,
            ])
            // Nearest first; cooks without a pin go last, same-area ones before others.
            ->sortBy(fn (array $row) => [
                // F68: an office's own cooks first, so its lunch comes from few kitchens.
                $row['kitchen']->office_load > 0 ? 0 : 1,
                $row['distance_m'] === null ? 1 : 0,
                $row['distance_m'] ?? ($row['kitchen']->area_id === $customer->area_id ? 0 : 1),
                $row['kitchen']->display_name,
            ])
            ->values();
    }

    /** @return array{kitchen: Kitchen, distance_m: ?int}|null */
    public function suggestCook(Customer $customer): ?array
    {
        return $this->freeCooks($customer)->first();
    }

    /** Shahidars working in the customer's area, fewest regular customers first. */
    public function shahidars(Customer $customer): Collection
    {
        return User::role(Roles::SHAHIDAR)
            ->servesArea($customer->area_id)
            ->withCount(['shahidarPairings as load' => fn ($query) => $query->whereNull('ended_at')])
            // Owner (20 Dec): the area's own managers first; an all-areas manager is the backup.
            ->orderBy('all_areas')->orderBy('load')->orderBy('name')
            ->get();
    }

    public function suggestShahidar(Customer $customer): ?User
    {
        return $this->shahidars($customer)->first();
    }

    /** "প্রায় ৮০০ মিটার" / "প্রায় ২.৩ কিমি", rounded so it never pinpoints a home. */
    public static function distanceText(?int $metres): string
    {
        if ($metres === null) {
            return 'দূরত্ব জানা নেই';
        }
        $text = $metres < 1000
            ? Order::banglaDigits((string) max(100, (int) (round($metres / 100) * 100))).' মিটার'
            : Order::banglaDigits(rtrim(rtrim(number_format(round($metres / 1000, 1), 1), '0'), '.')).' কিমি';

        return 'প্রায় '.Order::banglaDigits($text);
    }

    /** The line shown above the cook picker. */
    public function suggestionLine(Customer $customer): string
    {
        $cook = $this->suggestCook($customer);
        if (! $cook) {
            return 'এখন কোনো খালি গৃহিণী নেই — সব অনুমোদিত গৃহিণীর দিনের প্লেট আগে থেকেই বুক করা।';
        }
        [, $approx] = $this->origin($customer);
        $line = 'প্ল্যাটফর্মের সাজেশন: '.$cook['kitchen']->display_name.' ('.($cook['kitchen']->area?->name ?? 'এলাকা নেই').'), '.self::distanceText($cook['distance_m']).' দূরে';
        if ($approx) {
            $line .= ' — গ্রাহকের বাসার পিন নেই, তাই এলাকার মাঝখান থেকে আন্দাজ';
        }

        return $line.'।';
    }

    /** F129: cooks with more plates booked in some meal than she gives, id => id. */
    public static function overloadedCookIds(): Collection
    {
        return Kitchen::query()->whereRaw(Kitchen::overBookedSql())->pluck('id', 'id');
    }
}
