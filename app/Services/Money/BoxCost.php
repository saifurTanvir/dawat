<?php

namespace App\Services\Money;

use App\Models\AppSetting;
use App\Models\Kitchen;
use App\Models\Order;

/**
 * F215 (owner, 18 Dec): Dawat's food box has a price, set once for everyone. A share of it
 * (say 40%) comes off the cook's money; the rest (60%) is added to the price the customer
 * sees — inside the plate price, not as a separate line. The customer's share is rounded
 * up to a whole taka and the cook's share is what is left, so the two always make the box.
 * Fixed on each box when it is made; boxes made before keep their old money.
 * A box picked up from the cook herself uses no Dawat box, so nothing is added there.
 */
class BoxCost
{
    public const KEY = 'box_cost';

    /** @return array{paisa: int, cook_pct: int} */
    public static function setting(): array
    {
        $s = AppSetting::get(self::KEY);

        return ['paisa' => max(0, (int) ($s['paisa'] ?? 0)), 'cook_pct' => min(100, max(0, (int) ($s['cook_pct'] ?? 0)))];
    }

    /** Per plate: what the customer pays towards the box and what comes off the cook. @return array{customer: int, cook: int} */
    public static function perPlate(): array
    {
        ['paisa' => $box, 'cook_pct' => $pct] = self::setting();
        if ($box <= 0) {
            return ['customer' => 0, 'cook' => 0];
        }
        $customer = (int) (ceil($box * (100 - $pct) / 100 / 100) * 100);
        $customer = min($box, $customer);

        return ['customer' => $customer, 'cook' => $box - $customer];
    }

    public static function customerPerPlate(): int
    {
        return self::perPlate()['customer'];
    }

    public static function cookPerPlate(): int
    {
        return self::perPlate()['cook'];
    }

    /** Called while an order is saved (Order::booted). */
    public static function stamp(Order $order, bool $force = false): void
    {
        if ($order->cook_settlement_id) {
            return;
        }
        $isNew = ! $order->exists;
        $hadBox = (int) $order->getOriginal('box_customer_paisa') + (int) $order->getOriginal('box_cook_paisa') > 0;
        if (! $isNew && ! $hadBox) {
            return; // made before the box price — keeps its old money
        }
        if (! $isNew && ! $force && ! $order->isDirty(['plates', 'payment_method', 'receive', 'kitchen_id'])) {
            return;
        }
        $delivered = $order->kitchen_id && $order->payment_method !== 'cash_to_cook' && $order->receive !== 'self';
        $share = $isNew ? self::perPlate() : [
            // keep the per-plate split the box was made with
            'customer' => intdiv((int) $order->getOriginal('box_customer_paisa'), max(1, (int) $order->getOriginal('plates'))),
            'cook' => intdiv((int) $order->getOriginal('box_cook_paisa'), max(1, (int) $order->getOriginal('plates'))),
        ];
        if ($isNew && ! $delivered && $share['customer'] + $share['cook'] > 0) {
            $share = ['customer' => 0, 'cook' => 0];
        }
        $plates = max(1, (int) $order->plates);
        $order->box_customer_paisa = $delivered ? $share['customer'] * $plates : 0;
        // F262: a cook on flat pay gets exactly her amount — her box share isn't taken off.
        $kitchen = $order->kitchen_id ? ($order->relationLoaded('kitchen') ? $order->kitchen : Kitchen::find($order->kitchen_id)) : null;
        if ($force && ! $isNew && $share['cook'] === 0 && PayModes::cookPay($kitchen) === null) {
            $share['cook'] = self::perPlate()['cook']; // she names her price again: her box share is back
        }
        $order->box_cook_paisa = $delivered && PayModes::cookPay($kitchen) === null ? min((int) $order->food_paisa, $share['cook'] * $plates) : 0;
    }
}
