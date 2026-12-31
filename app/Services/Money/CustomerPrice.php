<?php

namespace App\Services\Money;

use App\Enums\MealSlot;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Post;
use App\Services\Delivery\HomeTrips;
use App\Services\Delivery\OfficeTrips;
use App\Support\Geo\GeoPoint;

/**
 * F121 (owner, 30 Nov): a customer sees one price per plate — the cook's price
 * with delivery already inside. No delivery line, no breakdown anywhere a
 * customer looks; the cook still sees what she will get.
 *
 * Inside, orders keep food_paisa (the cook's price) and delivery_fee_paisa
 * apart for the books; delivery is the fee per plate for that area
 * (its own, its zone's or everyone's — DeliveryFees).
 */
final class CustomerPrice
{
    /** Delivery per plate in this area. */
    public static function delivery(?Area $area): int
    {
        return DeliveryFees::forArea($area);
    }

    /** What a customer pays for one delivered plate at this cook's price. */
    public static function plate(int $cookPaisa, ?Area $area): int
    {
        return $cookPaisa + self::delivery($area) + BoxCost::customerPerPlate(); // F215
    }

    /**
     * F179: what this customer will likely pay per plate on that day: an office customer's
     * delivery is their trip's estimated share; anyone else's is the area's charge.
     *
     * @return array{paisa: int, estimate: bool}
     */
    public static function forCustomer(int $cookPaisa, Customer $customer, string $date, MealSlot $slot): array
    {
        if (($flat = PayModes::flatFor($customer)) !== null) {
            return ['paisa' => $flat, 'estimate' => false]; // F262
        }
        $trip = $customer->company_id ? app(OfficeTrips::class)->forecast($customer, $date, $slot) : null;

        return ['paisa' => $cookPaisa + ($trip ?? self::deliveryFor($customer)) + BoxCost::customerPerPlate(), 'estimate' => $trip !== null];
    }

    /**
     * F180: a customer's delivery per plate. At home: their own trip from the cook (at
     * least the fare's floor). At an office: the trip's share when the day and meal are
     * known, else the area's charge until the trips form.
     */
    public static function deliveryFor(Customer $customer, ?Kitchen $kitchen = null, ?string $date = null, ?MealSlot $slot = null): int
    {
        if ($customer->company_id) {
            return ($date && $slot ? app(OfficeTrips::class)->forecast($customer, $date, $slot) : null) ?? self::delivery($customer->area);
        }

        return app(HomeTrips::class)->perPlate($customer, $kitchen);
    }

    /** F180: a home box's delivery for an order (an office box gets its trip's share when it joins the trip). */
    public static function orderDelivery(Customer $customer, ?Kitchen $kitchen, int $plates): int
    {
        return $customer->company_id
            ? self::delivery($customer->area) * max(1, $plates)
            : app(HomeTrips::class)->fee($kitchen ?? $customer->pairing?->kitchen, $customer->location, $plates);
    }

    /** F180: the highest cook price within this customer's "most per plate". */
    /** F262: the cook's price above which this customer is asked first — none for a flat-price customer (the cook's price isn't theirs). */
    public static function limitFor(Customer $customer, ?Kitchen $kitchen = null): ?int
    {
        return PayModes::flatFor($customer) === null ? self::cookCeilingFor($customer->max_price_paisa, $customer, $kitchen) : null;
    }

    public static function cookCeilingFor(?int $maxPaisa, Customer $customer, ?Kitchen $kitchen = null): ?int
    {
        return $maxPaisa === null ? null : $maxPaisa - self::deliveryFor($customer, $kitchen) - BoxCost::customerPerPlate();
    }

    /**
     * A post's delivered price for one plate. F180: a one-off box is a trip of its own; with
     * no buyer's place known this is the fare's floor (base + one house, at least the minimum).
     */
    public static function post(Post $post, ?GeoPoint $door = null, bool $exact = false): int
    {
        return (int) $post->price_paisa + app(HomeTrips::class)->fee($post->kitchen, $door, 1, $exact) + BoxCost::customerPerPlate();
    }

    /**
     * A customer's "most per plate" is in the price they see; the highest cook
     * price that fits it in their area.
     */
    public static function cookCeiling(?int $maxPaisa, ?Area $area): ?int
    {
        return $maxPaisa === null ? null : $maxPaisa - self::delivery($area) - BoxCost::customerPerPlate();
    }
}
