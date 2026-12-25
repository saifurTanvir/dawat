<?php

namespace App\Services\Kitchens;

use App\Actions\PairCustomer;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Admin\Removal;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Services\Regular\PairingSuggester;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner (25 Dec, sheet case CS-06): a cook put on hold ("সাময়িক বন্ধ") cooks for nobody,
 * so her boxes booked for today and later are cancelled — not left waiting for food that
 * will not come — her live posts come off the feed, and each customer and area manager is told.
 *
 * Owner (25 Dec, F243): her regular customers are not left hanging either. The admin picks
 * another cook for each one in the same form (the nearest free cook is filled in), or puts
 * them on the "জুটির অপেক্ষায়" list. A cook that turns out full by the time it is saved
 * leaves that customer on the list, and the admin is told who.
 */
class SuspendKitchen
{
    public const REASON = 'গৃহিণী সাময়িক বন্ধ';

    /** The picker's "no cook yet" choice. */
    public const WAIT = 'wait';

    public function __construct(private BookingPlanner $planner, private PairingSuggester $suggester) {}

    /** Her customers now, with the cooks that could take each one (nearest first, she is left out). */
    public function customers(Kitchen $kitchen): Collection
    {
        return Pairing::open()->where('kitchen_id', $kitchen->id)
            ->with(['customer.user', 'customer.area', 'customer.pairing', 'shahidar'])->get()
            ->map(fn (Pairing $p) => [
                'pairing' => $p,
                'cooks' => $this->suggester->freeCooks($p->customer)
                    ->reject(fn (array $row) => $row['kitchen']->id === $kitchen->id)->values(),
            ]);
    }

    /**
     * @param  array<int|string, int|string|null>  $moves  pairing id => new kitchen id, or WAIT/null for the waiting list
     * @return array{cancelled: int, moved: list<string>, waiting: list<string>, full: list<string>}
     */
    public function __invoke(Kitchen $kitchen, User $by, string $reason, array $moves = []): array
    {
        $result = DB::transaction(function () use ($kitchen, $by, $reason) {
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

            return ['cancelled' => $orders->count(), 'moved' => [], 'waiting' => [], 'full' => []];
        });

        // Her customers, one by one: each move stands on its own, so one full cook does not undo the rest.
        foreach (Pairing::open()->where('kitchen_id', $kitchen->id)->with(['customer.user', 'shahidar'])->get() as $pairing) {
            $customer = $pairing->customer;
            $name = $customer->user?->name ?? 'গ্রাহক';
            $to = $moves[$pairing->id] ?? null;
            $cook = $to && $to !== self::WAIT ? Kitchen::find((int) $to) : null;

            if ($cook) {
                $shahidar = $pairing->shahidar?->isShahidar() && $pairing->shahidar->servesArea($customer->area_id)
                    ? $pairing->shahidar : $this->suggester->suggestShahidar($customer);
                try {
                    if (! $shahidar) {
                        throw ValidationException::withMessages(['shahidar_id' => 'এলাকা ম্যানেজার নেই']);
                    }
                    app(PairCustomer::class)($customer, $cook, $shahidar, $by, self::REASON.' — '.$reason);
                    Push::toUser($customer->user_id, 'আপনার নতুন গৃহিণী', "আগের গৃহিণী এখন খাবার দিতে পারছেন না, তাই এখন থেকে {$cook->display_name} আপনার খাবার রাঁধবেন। দাম বা অন্য কিছু জানতে দাওয়াতকে ফোন করুন।", '/regular', 'new-cook-'.$customer->id);
                    $result['moved'][] = "{$name} → {$cook->display_name}";

                    continue;
                } catch (ValidationException) {
                    $result['full'][] = "{$name} ({$cook->display_name}-এর জায়গা নেই)";
                }
            }

            app(Removal::class)->unpair($customer, $by, self::REASON.' — '.$reason);
            Push::toUser($customer->user_id, 'নতুন গৃহিণী খোঁজা হচ্ছে', 'আপনার গৃহিণী এখন খাবার দিতে পারছেন না। দাওয়াত টিম শিগগির নতুন গৃহিণী ঠিক করে আপনাকে জানাবে।', '/regular', 'new-cook-'.$customer->id);
            if (! $cook) {
                $result['waiting'][] = $name;
            }
        }

        return $result;
    }

    /** One line for the admin after saving. */
    public static function summary(array $r): ?string
    {
        $bn = fn (int $n) => Order::banglaDigits((string) $n);
        $lines = array_filter([
            $r['cancelled'] ? $bn($r['cancelled']).'টা বুক হওয়া বক্স বাতিল হলো; গ্রাহক আর এলাকা ম্যানেজার জানলেন।' : null,
            $r['moved'] ? 'নতুন গৃহিণী: '.implode(', ', $r['moved']).'।' : null,
            $r['full'] ? 'জায়গা না থাকায় জুটির অপেক্ষায় গেলেন: '.implode(', ', $r['full']).'।' : null,
            $r['waiting'] ? 'জুটির অপেক্ষায়: '.implode(', ', $r['waiting']).'।' : null,
        ]);

        return $lines ? implode(' ', $lines) : null;
    }
}
