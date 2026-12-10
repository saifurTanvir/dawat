<?php

namespace App\Services\Money;

use App\Enums\MealSlot;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Post;
use App\Services\Delivery\OfficeTrips;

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
        return $cookPaisa + self::delivery($area);
    }

    /**
     * F179: what this customer will likely pay per plate on that day: an office customer's
     * delivery is their trip's estimated share; anyone else's is the area's charge.
     *
     * @return array{paisa: int, estimate: bool}
     */
    public static function forCustomer(int $cookPaisa, Customer $customer, string $date, MealSlot $slot): array
    {
        $trip = app(OfficeTrips::class)->forecast($customer, $date, $slot);

        return ['paisa' => $cookPaisa + ($trip ?? self::delivery($customer->area)), 'estimate' => $trip !== null];
    }

    /** A post's delivered price, with its area's fee. */
    public static function post(Post $post): int
    {
        $area = $post->relationLoaded('area') && $post->area ? $post->area : $post->kitchen?->area;

        return self::plate((int) $post->price_paisa, $area);
    }

    /**
     * A customer's "most per plate" is in the price they see; the highest cook
     * price that fits it in their area.
     */
    public static function cookCeiling(?int $maxPaisa, ?Area $area): ?int
    {
        return $maxPaisa === null ? null : $maxPaisa - self::delivery($area);
    }
}
