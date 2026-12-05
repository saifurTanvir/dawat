<?php

namespace App\Services\Money;

use App\Models\Area;
use App\Models\Post;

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
