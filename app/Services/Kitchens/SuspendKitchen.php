<?php

namespace App\Services\Kitchens;

use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use Illuminate\Support\Facades\DB;

/**
 * Owner (25 Dec, sheet case CS-06): a cook put on hold ("সাময়িক বন্ধ") cooks for nobody,
 * so her boxes booked for today and later are cancelled — not left waiting for food that
 * will not come — her live posts come off the feed, and each customer and area manager is told.
 */
class SuspendKitchen
{
    public const REASON = 'গৃহিণী সাময়িক বন্ধ';

    public function __construct(private BookingPlanner $planner) {}

    /** @return int how many boxes were cancelled */
    public function __invoke(Kitchen $kitchen, User $by, string $reason): int
    {
        return DB::transaction(function () use ($kitchen, $by, $reason) {
            $kitchen->suspend($by, $reason);

            $kitchen->posts()->where('status', PostStatus::Live)
                ->update(['status' => PostStatus::Hidden, 'plates_left' => 0]);

            $orders = Order::where('kitchen_id', $kitchen->id)
                ->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])
                ->whereDate('service_date', '>=', BookingPlanner::today())
                ->with('customer')->get();

            foreach ($orders as $order) {
                $this->planner->cancel($order, ActForCook::role($by), self::REASON);
                $day = $order->service_date->toDateString() === BookingPlanner::today() ? 'আজ' : $order->service_date->format('j/n').' তারিখ';
                Push::toUser($order->customer?->user_id ?? $order->buyer_id, $day.' '.$order->meal_slot->of().' খাবার আসছে না',
                    'আপনার গৃহিণী এখন খাবার দিতে পারছেন না, তাই বক্সটা বাতিল হলো — টাকা লাগবে না। দাওয়াত টিম যোগাযোগ করবে।', '/regular', 'cook-suspended-'.$order->id);
                if ($order->shahidar_id) {
                    Push::toUser($order->shahidar_id, 'একটা বক্স বাতিল', $kitchen->display_name.' সাময়িক বন্ধ — '.$day.' '.$order->meal_slot->of().'র বক্সটা আর নিতে হবে না।', '/shahidar', 'cook-suspended-am-'.$order->id);
                }
            }

            return $orders->count();
        });
    }
}
