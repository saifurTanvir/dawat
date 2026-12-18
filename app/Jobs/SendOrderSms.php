<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Money\BoxCost;
use App\Services\Money\CustomerPrice;
use App\Services\Otp\OtpDeliveryFailedException;
use App\Services\Otp\OtpPurpose;
use App\Services\Otp\OtpSender;
use App\Services\Push\OrderPushes;
use App\Services\Settings\Cutoffs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * F26: tells a regular customer about today's box (or that there is none).
 * F37: also sends free phone notifications; the SMS goes only when ORDER_SMS_ENABLED.
 */
class SendOrderSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    /** @param  string  $to  recipient (customer/buyer) or cook */
    public function __construct(public int $orderId, public OtpPurpose $purpose, public string $code = '', public string $to = 'recipient') {}

    public function handle(OtpSender $sender): void
    {
        $order = Order::with(['customer.user', 'buyer', 'kitchen.user', 'shahidar'])->find($this->orderId);
        if (! $order) {
            return;
        }

        // F37: the free phone notification goes first, once (not on SMS retries).
        if ($this->attempts() === 1) {
            OrderPushes::send($order, $this->purpose, $this->code, $this->to);
        }

        if (! config('dawat.orders.sms')) {
            return;
        }

        try {
            $phone = $this->to === 'cook' ? $order->kitchen->user->phone : $order->recipient()->phone;
            $sender->send($phone, $this->code, $this->purpose, [
                'slot' => $order->meal_slot->label(),
                'title' => $order->title ?? '',
                'plates' => Order::banglaDigits($order->plates),
                // F217: the customer hears about an offer: "১৫০ (অফারে ৳১০০ ছাড়)"
                'total' => Order::banglaDigits(intdiv($order->totalPaisa(), 100)).($this->to !== 'cook' && $order->offerOffPaisa() > 0 ? ' (অফারে ৳'.Order::banglaDigits(intdiv($order->offerOffPaisa(), 100)).' ছাড়)' : ''),
                'box' => $order->code(),
                'kitchen' => $order->kitchen->display_name,
                // F121: the customer's price per plate, delivery inside (a held box has no delivery yet).
                // F180: the plate with this customer's delivery (a box still being asked carries none yet).
                // F215: with the customer's share of the food box.
                'price' => Order::banglaDigits(intdiv(intdiv($order->food_paisa, max(1, $order->plates)) + ($order->customer ? CustomerPrice::deliveryFor($order->customer, $order->kitchen) + BoxCost::customerPerPlate() : intdiv($order->delivery_fee_paisa + (int) $order->box_customer_paisa, max(1, $order->plates))), 100) - intdiv($order->offerOffPaisa(), max(1, $order->plates) * 100)), // F218: less the offer, per plate
                'limit' => Order::banglaDigits(intdiv((int) $order->customer?->max_price_paisa, 100)),
                'receive' => $order->isSelfPickup() ? 'ক্রেতা নিজে নেবেন, তাঁকে ফোন করে জায়গা বলুন।' : 'এলাকা ম্যানেজার নিতে আসবেন।',
                'minutes' => Order::banglaDigits(Cutoffs::number('price_ask_minutes', $order->customer)),
                'decline_minutes' => Order::banglaDigits(Cutoffs::number('decline_minutes', $order->kitchen)), // F177
                'manager' => $order->shahidar?->name ?? '',
                // F29: a one-off buyer's name and note go to the cook.
                'buyer' => $order->isOneOff() ? trim((string) $order->recipient()->name) : '',
                'note' => $order->isOneOff() ? (string) $order->buyer_note : '',
            ]);
        } catch (OtpDeliveryFailedException $e) {
            // Logged by the sender; retry a couple of times, then give up quietly.
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);
        }
    }
}
