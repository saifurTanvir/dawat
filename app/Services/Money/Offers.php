<?php

namespace App\Services\Money;

use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F211 (owner, 18 Dec): an offer on one meal. Nothing the others get changes — the cook's price,
 * the real delivery fare, the rider's and the Operation Head's pay — and Dawat's gift is kept apart:
 * - offer_paisa (≤ 0): what the customer is let off, in whole taka (food × food% + delivery × delivery%);
 *   the box's total, the bill and the cash to collect all include it.
 * - cook_offer_paisa: the part of Dawat's fee the cook keeps (Dawat's fee × cook%); her fee on the
 *   box is that much lower, so every payout of hers already counts it.
 */
final class Offers
{
    /** Run on a box as it is saved; $cookRestamped = CookFees just set her full fee again. */
    public static function stamp(Order $order, bool $cookRestamped): void
    {
        $offer = $order->offer_id ? ($order->relationLoaded('offer') && $order->offer?->id === $order->offer_id ? $order->offer : Offer::find($order->offer_id)) : null;

        // The customer's part is fixed once the box is paid or on a bill.
        if ($order->paid_at === null && $order->bill_id === null) {
            $off = $offer ? (int) $order->food_paisa * $offer->food_pct / 100 + max(0, (int) $order->delivery_fee_paisa) * $offer->delivery_pct / 100 : 0;
            $order->offer_paisa = -min((int) $order->food_paisa + max(0, (int) $order->delivery_fee_paisa), (int) round($off / 100) * 100);
        }
        // The cook's part only while her fee is being worked out (not after she is paid).
        if ($cookRestamped) {
            $waive = $offer ? (int) round((int) $order->platform_fee_paisa * $offer->cook_fee_pct / 100) : 0;
            $order->cook_offer_paisa = $waive;
            $order->platform_fee_paisa = (int) $order->platform_fee_paisa - $waive;
        }
    }

    /** An admin puts an offer on a meal (or takes it off with null). */
    public function apply(Order $order, ?Offer $offer, User $by): Order
    {
        return DB::transaction(function () use ($order, $offer) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->paid_at !== null || $order->bill_id !== null) {
                throw ValidationException::withMessages(['offer' => 'এই বক্সের টাকা নেওয়া হয়ে গেছে বা বিলে উঠেছে — এখন অফার বদলানো যাবে না।']);
            }
            if ($offer && ! ($offer->active ?? true)) {
                throw ValidationException::withMessages(['offer' => 'অফারটা বন্ধ করা আছে।']);
            }
            $order->offer_id = $offer?->id;
            $order->save(); // Order::saving stamps the amounts (the activity log records who changed it)

            return $order;
        });
    }

    /** What an offer has cost Dawat so far (boxes not cancelled). @return array{boxes: int, customer: int, cook: int, total: int} */
    public static function cost(Offer $offer): array
    {
        $row = Order::where('offer_id', $offer->id)->whereNotIn('status', ['cancelled'])
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(-offer_paisa),0) AS customer, COALESCE(SUM(cook_offer_paisa),0) AS cook')->first();

        return ['boxes' => (int) $row->n, 'customer' => (int) $row->customer, 'cook' => (int) $row->cook, 'total' => (int) $row->customer + (int) $row->cook];
    }
}
