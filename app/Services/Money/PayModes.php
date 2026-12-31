<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\BookingPlanner;

/**
 * F262 (owner, 31 Dec): how each side pays or is paid.
 *
 * Customer — "flat" (the default): every plate costs exactly their price (৳200 to start, set per
 * customer), whatever the cook, the delivery or the box cost. Inside, the box keeps its food,
 * delivery and box parts for the books; orders.flat_paisa is the difference that makes the total
 * come to the flat price (Dawat's gain or cost). Offers and the 5th-meal discount still come off.
 * "dynamic": food + delivery + box as before.
 *
 * Cook — one who doesn't name her price (kitchens.sets_price off, the default) gets exactly her
 * own amount per delivered plate (kitchens.cook_pay_paisa, ৳120 to start): nothing comes off.
 * One who names her price is paid as before (Dawat's fee and the box share off her price).
 *
 * Changes reach the boxes from today on that aren't paid, billed or settled yet.
 */
final class PayModes
{
    public const CUSTOMER_MODES = ['flat' => 'নির্দিষ্ট দাম (সব মিলিয়ে)', 'dynamic' => 'হিসাব করা দাম (খাবার + ডেলিভারি + বক্স)'];

    public const DEFAULT_FLAT_PAISA = 20000;

    public const DEFAULT_COOK_PAY_PAISA = 12000;

    /** A flat customer's price per plate, or null for one paying the worked-out price. */
    public static function flatFor(?Customer $customer): ?int
    {
        return $customer && $customer->price_mode !== 'dynamic' ? max(100, (int) ($customer->flat_price_paisa ?: self::DEFAULT_FLAT_PAISA)) : null;
    }

    /** A cook's flat pay per plate, or null for one who names her price. */
    public static function cookPay(?Kitchen $kitchen): ?int
    {
        // cook_pay_paisa null: the old way (fees off Dawat's plate price) — only boxes from before F262 and tests
        return $kitchen && ! $kitchen->sets_price && $kitchen->cook_pay_paisa !== null ? max(0, (int) $kitchen->cook_pay_paisa) : null;
    }

    /** Sets orders.flat_paisa (Order::saving, after the other parts). A box already paid or billed keeps its money. */
    public static function stamp(Order $order): void
    {
        if ($order->exists && ($order->getOriginal('paid_at') || $order->getOriginal('bill_id'))) {
            return;
        }
        $customer = $order->customer_id ? ($order->relationLoaded('customer') ? $order->customer : Customer::find($order->customer_id)) : null;
        $flat = self::flatFor($customer);
        $order->flat_paisa = $flat === null ? 0 : $flat * max(1, (int) $order->plates)
            - ((int) $order->food_paisa + (int) $order->delivery_fee_paisa + (int) $order->receiver_paisa + (int) $order->box_customer_paisa);
    }

    /** Boxes from today on whose money can still change. */
    private static function open()
    {
        return Order::where('service_date', '>=', BookingPlanner::today())
            ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed]);
    }

    /** A customer's price changed: their open boxes follow. */
    public static function refreshCustomer(Customer $customer): int
    {
        $n = 0;
        self::open()->where('customer_id', $customer->id)->whereNull('paid_at')->whereNull('bill_id')->get()
            ->each(function (Order $o) use (&$n) {
                self::stamp($o);
                if ($o->isDirty('flat_paisa')) {
                    $o->save();
                    $n++;
                }
            });

        return $n;
    }

    /** A cook's pay changed: her open boxes not yet settled follow. */
    public static function refreshKitchen(Kitchen $kitchen): int
    {
        $n = 0;
        self::open()->where('kitchen_id', $kitchen->id)->whereNull('cook_settlement_id')->get()
            ->each(function (Order $o) use ($kitchen, &$n) {
                $o->setRelation('kitchen', $kitchen);
                app(CookFees::class)->stamp($o);
                BoxCost::stamp($o, force: true);
                if ($o->isDirty()) {
                    $o->save();
                    $n++;
                }
            });

        return $n;
    }

    /** F262 go-live: every open box from today on, both sides. */
    public static function refreshAll(): int
    {
        $n = 0;
        self::open()->with(['customer', 'kitchen'])->get()->each(function (Order $o) use (&$n) {
            if (! $o->cook_settlement_id && $o->kitchen) {
                app(CookFees::class)->stamp($o);
                BoxCost::stamp($o, force: true);
            }
            if (! $o->paid_at && ! $o->bill_id) {
                self::stamp($o);
            }
            if ($o->isDirty()) {
                $o->save();
                $n++;
            }
        });

        return $n;
    }

    /**
     * Owner (31 Dec, "আজকেরটাও"): today's boxes already paid at the old price come to the flat price too.
     * The box is changed through the money control, so what was paid over is left as an adjustment owed
     * to the customer (and a hand-over already made follows).
     */
    public static function squarePaid(string $date, User $by): int
    {
        $n = 0;
        Order::whereDate('service_date', $date)->whereNotNull('customer_id')
            ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])
            ->where(fn ($q) => $q->whereNotNull('paid_at')->orWhereNotNull('bill_id'))
            ->with('customer')->get()
            ->each(function (Order $o) use ($by, &$n) {
                $flat = self::flatFor($o->customer);
                $want = $flat === null ? 0 : $flat * max(1, (int) $o->plates)
                    - ((int) $o->food_paisa + (int) $o->delivery_fee_paisa + (int) $o->receiver_paisa + (int) $o->box_customer_paisa);
                if ($flat !== null && $want !== (int) $o->flat_paisa) {
                    app(MoneyControl::class)->edit($o, ['flat_paisa' => $want], 'নতুন নির্দিষ্ট দাম (৩১ ডিসেম্বর থেকে)', $by);
                    $n++;
                }
            });

        return $n;
    }
}
