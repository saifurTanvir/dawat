<?php

namespace App\Services\Exceptions;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\KitchenDayOff;
use App\Models\KitchenServeDay;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\Remark;
use App\Models\User;
use App\Services\Kitchens\ActForCook;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Services\Regular\CustomerDay;
use App\Services\Regular\NoAnswer;
use App\Services\Settings\Cutoffs;
use App\Services\Shahidars\AmDay;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F176 (owner, 9 Dec): the admin or the area manager changes a cook's or a customer's
 * today or tomorrow outside the usual times — cooking or not, what, at what price; eating
 * or not. A reason is always written; the person is told. No room on the post? It grows.
 */
class DayOverride
{
    /** Booking it from the day's cancelled "আজ রান্না নেই" placeholder. */
    private const OFF_REASON = 'আজ রান্না নেই';

    public function __construct(
        private readonly BookingPlanner $planner,
        private readonly CookDay $cookDay,
        private readonly ActForCook $act,
    ) {}

    /* ---------- who may ---------- */

    public static function mayKitchen(User $by, Kitchen $kitchen): bool
    {
        // Owner (1 Jan 2027): admin and Customer Experience (any staff role) can do it any time.
        return $by->hasRole(Roles::ADMIN) || $by->isStaff() || ($by->isShahidar() && AmDay::hasKitchen($by, $kitchen));
    }

    public static function mayCustomer(User $by, Customer $customer): bool
    {
        return $by->hasRole(Roles::ADMIN) || $by->isStaff()
            || ($by->isShahidar() && Pairing::open()->where('customer_id', $customer->id)->where('shahidar_id', $by->id)->exists());
    }

    private static function reason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'কেন বদলাচ্ছেন লিখুন।']);
        }

        return mb_substr($reason, 0, 200);
    }

    private static function dayWord(string $day): string
    {
        return $day === 'today' ? 'আজ' : 'কাল';
    }

    private static function taka(int $paisa): string
    {
        return '৳'.Order::banglaDigits((string) intdiv($paisa, 100));
    }

    /* ---------- cook ---------- */

    /** Cooking tomorrow or not, outside her 3pm–9pm window. */
    public function cookTomorrow(Kitchen $kitchen, bool $serving, User $by, string $reason): void
    {
        $reason = self::reason($reason);
        $tomorrow = CookDay::now()->addDay()->toDateString();
        $this->act->run($kitchen, $by, 'override', 'কাল খাবার '.($serving ? 'দেবেন' : 'দেবেন না').' — '.$reason, function () use ($kitchen, $serving, $by, $tomorrow) {
            KitchenServeDay::updateOrCreate(['kitchen_id' => $kitchen->id, 'date' => $tomorrow], ['serving' => $serving, 'set_by' => $by->id]);
        });
        if (! $serving) {
            CookDay::tellCxTomorrowOff($kitchen, $tomorrow); // F188
        }
    }

    /** Tomorrow's dish and price after menu_until; customers already told hear the new one. */
    public function cookTomorrowMenu(Kitchen $kitchen, MealSlot $slot, string $title, int $pricePaisa, User $by, string $reason): CookMenu
    {
        $reason = self::reason($reason);
        [$title, $pricePaisa] = self::dish($title, $pricePaisa);
        $tomorrow = CookDay::now()->addDay()->toDateString();

        $menu = $this->act->run($kitchen, $by, 'override', "কাল {$slot->of()}: {$title} · ".self::taka($pricePaisa).' — '.$reason, function () use ($kitchen, $slot, $title, $pricePaisa, $by, $tomorrow) {
            if (! CookDay::serving($kitchen, $tomorrow)) {
                KitchenServeDay::updateOrCreate(['kitchen_id' => $kitchen->id, 'date' => $tomorrow], ['serving' => true, 'set_by' => $by->id]);
            }
            $menu = CookMenu::for($kitchen, $tomorrow, $slot) ?? new CookMenu(['kitchen_id' => $kitchen->id, 'date' => $tomorrow, 'meal_slot' => $slot]);
            $menu->fill(['title' => $title, 'price_paisa' => $pricePaisa, 'auto' => false, 'sent_by' => $by->id])->save();
            // F266: a meal closed for "no menu" is open again
            KitchenDayOff::where('kitchen_id', $kitchen->id)->whereDate('date', $tomorrow)->where('meal_slot', $slot->value)->where('reason', 'no_menu')->delete();

            return $menu;
        });

        // Customers hear at menu_until; after it (or once told) they hear the new dish now.
        if ($menu->customers_told_at !== null || Cutoffs::passed('menu_until', CookDay::now(), $kitchen)) {
            $menu->forceFill(['customers_told_at' => null])->save();
            $this->cookDay->tellMenu($menu->fresh());
        }

        return $menu;
    }

    /** "আজ রান্না নেই" for one meal, after boxes are booked: the customers are cancelled and told. */
    public function cookTodayOff(Kitchen $kitchen, MealSlot $slot, User $by, string $reason): int
    {
        $reason = self::reason($reason);
        $post = CookDay::todayPost($kitchen, $slot);

        return $this->act->run($kitchen, $by, 'override', "আজ {$slot->of()}: রান্না নেই — {$reason}", function () use ($kitchen, $slot, $post, $reason, $by) {
            $n = 0;
            // Boxes already booked on today's post are cancelled one by one (the customer is told by the cancel push below).
            if ($post) {
                foreach ($post->orders()->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->get() as $order) {
                    $this->planner->cancel($order, self::by($by), self::OFF_REASON.' — '.$reason);
                    Push::toUser($order->customer?->user_id, 'আজ '.$slot->of().' খাবার আসছে না', 'গৃহিণী আজ রান্না করতে পারছেন না। এলাকা ম্যানেজার যোগাযোগ করবেন।', '/regular', 'override-off-'.$order->id);
                    $n++;
                }
                $post->forceFill(['plates_left' => 0, 'held_plates' => 0, 'hold_until_ready' => false, 'status' => PostStatus::SoldOut])->save();
            }
            $n += $this->planner->cookOff($kitchen, $slot)->count();

            return $n;
        });
    }

    /**
     * Today's dish and price. With a post already up: it is changed, and booked boxes not yet on
     * their way take the new price. Without one (she said no, or 7am passed her by): she cooks
     * today after all — the post goes up and her customers' boxes are booked.
     */
    public function cookToday(Kitchen $kitchen, MealSlot $slot, string $title, int $pricePaisa, User $by, string $reason): Post
    {
        $reason = self::reason($reason);
        [$title, $pricePaisa] = self::dish($title, $pricePaisa);
        $details = "আজ {$slot->of()}: {$title} · ".self::taka($pricePaisa).' — '.$reason;

        if ($post = CookDay::todayPost($kitchen, $slot)) {
            $changed = $this->act->run($kitchen, $by, 'override', $details, fn () => $this->changePost($post, $title, $pricePaisa), post: $post);
            foreach ($changed as $order) {
                Push::toUser($order->customer?->user_id, 'আজ '.$slot->of().' খাবার বদলেছে',
                    $title.' · '.self::taka(intdiv($order->totalPaisa(), max(1, (int) $order->plates))).' প্রতি প্লেট।', '/regular', 'override-menu-'.$order->id);
            }

            return $post->fresh();
        }

        return $this->act->run($kitchen, $by, 'override', $details, function () use ($kitchen, $slot, $title, $pricePaisa, $by) {
            $today = BookingPlanner::today();
            KitchenDayOff::where('kitchen_id', $kitchen->id)->whereDate('date', $today)->where('meal_slot', $slot->value)->delete();
            if (! CookDay::serving($kitchen, $today)) {
                // Only today: tomorrow keeps the answer it had.
                $tomorrow = CookDay::now()->addDay()->toDateString();
                if (! KitchenServeDay::where('kitchen_id', $kitchen->id)->whereDate('date', $tomorrow)->exists()) {
                    KitchenServeDay::create(['kitchen_id' => $kitchen->id, 'date' => $tomorrow, 'serving' => false, 'set_by' => $by->id]);
                }
                KitchenServeDay::updateOrCreate(['kitchen_id' => $kitchen->id, 'date' => $today], ['serving' => true, 'set_by' => $by->id]);
            }
            // Boxes "আজ রান্না নেই" cancelled earlier come back, unless the customer said no themselves.
            $revive = Order::where('kitchen_id', $kitchen->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)
                ->where('status', OrderStatus::Cancelled)->where('cancel_reason', 'like', self::OFF_REASON.'%')
                ->whereNotIn('customer_id', MealChoice::whereDate('service_date', $today)->where('meal_slot', $slot->value)->whereIn('choice', ['skip', 'change', 'pick'])->select('customer_id'))
                ->get();
            $pairings = Pairing::open()->where('kitchen_id', $kitchen->id)->whereIn('customer_id', $revive->pluck('customer_id'))->with('customer.area')->get();

            $menu = CookMenu::for($kitchen, $today, $slot) ?? new CookMenu(['kitchen_id' => $kitchen->id, 'date' => $today, 'meal_slot' => $slot]);
            $menu->fill(['title' => $title, 'price_paisa' => $pricePaisa, 'auto' => false, 'sent_by' => $by->id, 'customers_told_at' => $menu->customers_told_at ?? now()])->save();
            $post = $this->cookDay->publishMenu($menu, $kitchen, (int) $pairings->sum(fn (Pairing $p) => $p->customer->plates));
            foreach ($pairings as $p) {
                $this->bookForced($p, $post);
            }

            return $post->fresh();
        });
    }

    /** @return list<Order> the boxes that took the new price */
    private function changePost(Post $post, string $title, int $pricePaisa): array
    {
        return DB::transaction(function () use ($post, $title, $pricePaisa) {
            $post = Post::whereKey($post->id)->lockForUpdate()->firstOrFail();
            $post->forceFill(['title' => $title, 'price_paisa' => $pricePaisa])->save();
            CookMenu::where('post_id', $post->id)->update(['title' => $title, 'price_paisa' => $pricePaisa]);
            $changed = [];
            foreach ($post->orders()->where('status', '!=', OrderStatus::Cancelled)->with('customer.area')->get() as $order) {
                $order->title = $title;
                // Boxes already on their way keep the price they left with.
                if (in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking], true) && $order->cook_settlement_id === null) {
                    $order->food_paisa = $pricePaisa * max(1, (int) $order->plates);
                    $changed[] = $order;
                }
                $order->save();
            }

            return $changed;
        });
    }

    /* ---------- customer ---------- */

    /** Eating tomorrow or not, after 10pm, or on a day that isn't theirs. */
    public function customerTomorrow(Customer $customer, MealSlot $slot, bool $taking, User $by, string $reason): void
    {
        $reason = self::reason($reason);
        $tomorrow = CustomerDay::tomorrow();
        $this->choose($customer, $tomorrow, $slot, $taking, $by, $reason);
        $taking ? NoAnswer::confirm($customer, $tomorrow, $slot, $by) : NoAnswer::unconfirm($customer, $tomorrow, $slot); // F266
        $this->logCustomer($customer, $by, 'কাল '.$slot->of().' '.($taking ? 'খাবেন' : 'খাবেন না'), $reason);
    }

    /** Eating today or not, after the boxes are booked. A new box is booked on the cook's post, which grows if full. */
    public function customerToday(Customer $customer, MealSlot $slot, bool $taking, User $by, string $reason): ?Order
    {
        $reason = self::reason($reason);
        $today = BookingPlanner::today();
        $order = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->latest('id')->first();
        $result = null;

        if (! $taking) {
            if ($order && in_array($order->status, [OrderStatus::PickedUp, OrderStatus::Delivered], true)) {
                throw ValidationException::withMessages(['taking' => 'খাবার আগেই রওনা হয়ে গেছে, এখন বাদ দেওয়া যাবে না।']);
            }
            if ($order && in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking], true)) {
                $result = $this->planner->cancel($order, self::by($by), 'ব্যতিক্রম: '.$reason);
                if ($order->kitchen) {
                    Push::toUser($order->kitchen->user_id, 'আজ '.$slot->of().' এক বক্স কম', 'একজন গ্রাহক আজ খাবেন না — '.Order::banglaDigits((string) $order->plates).' প্লেট কম লাগবে।', '/cook', 'override-less-'.$order->id);
                }
            }
            $this->choose($customer, $today, $slot, false, $by, $reason);
        } else {
            if ($order && $order->status !== OrderStatus::Cancelled && $order->status !== OrderStatus::Failed) {
                throw ValidationException::withMessages(['taking' => 'আজ এই বেলার বক্স আগেই আছে।']);
            }
            $pairing = Pairing::open()->where('customer_id', $customer->id)->with(['customer.area', 'kitchen'])->first();
            if (! $pairing) {
                throw ValidationException::withMessages(['taking' => 'এই গ্রাহকের কোনো গৃহিণী ঠিক করা নেই।']);
            }
            $post = CookDay::todayPost($pairing->kitchen, $slot);
            // Owner (1 Jan 2027): she has a menu but nobody else eats (so no morning post) — put it up now.
            $menu = $post ? null : CookMenu::for($pairing->kitchen, $today, $slot);
            if ($menu && Cutoffs::passed('menu_publish', CookDay::now(), $pairing->kitchen)
                && ! KitchenDayOff::where('kitchen_id', $pairing->kitchen_id)->whereDate('date', $today)->where('meal_slot', $slot->value)->exists()) {
                MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->delete();
                $post = $this->cookToday($pairing->kitchen, $slot, $menu->title, (int) $menu->price_paisa, $by, $reason);
                $existing = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)
                    ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Failed])->first();
                if ($existing) { // the post booked them with it
                    $this->logCustomer($customer, $by, 'আজ '.$slot->of().' খাবেন', $reason);

                    return $existing;
                }
            }
            if (! $post) {
                if (Cutoffs::passed('menu_publish', CookDay::now(), $pairing->kitchen)) {
                    throw ValidationException::withMessages(['taking' => $pairing->kitchen->display_name.'-এর আজ '.$slot->of().' খাবার নেই — আগে গৃহিণীর আজকের খাবার চালু করুন।']);
                }
                // Before the morning post: booked with the rest when it goes up.
                $this->choose($customer, $today, $slot, true, $by, $reason);
            } else {
                MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->delete();
                $result = $this->bookForced($pairing, $post);
                Push::toUser($pairing->kitchen->user_id, 'আজ '.$slot->of().' এক বক্স বেশি',
                    'একজন গ্রাহক আজ খাবেন — আরও '.Order::banglaDigits((string) $result->plates).' প্লেট লাগবে।', '/cook', 'override-more-'.$result->id);
                if ($by->hasRole(Roles::ADMIN) && $pairing->shahidar_id) {
                    Push::toUser($pairing->shahidar_id, 'আজ '.$slot->of().' নতুন বক্স', ($customer->user?->name ?: 'একজন গ্রাহক').' — '.$pairing->kitchen->display_name.'-এর কাছ থেকে।', '/shahidar', 'override-more-am-'.$result->id);
                }
            }
        }
        $this->logCustomer($customer, $by, 'আজ '.$slot->of().' '.($taking ? 'খাবেন' : 'খাবেন না'), $reason);

        return $result;
    }

    /** A take/skip for a day, past the window and past the weekday rules. */
    private function choose(Customer $customer, string $date, MealSlot $slot, bool $taking, User $by, string $reason): void
    {
        $pairing = $customer->pairing()->first();
        $choice = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->first();
        $note = (self::by($by) === 'admin' ? 'দাওয়াত টিম' : 'এলাকা ম্যানেজার').': '.$reason;
        if ($taking) {
            $choice?->delete();
            $usual = in_array($slot->value, $customer->meal_slots ?? [], true) && $customer->takesOn($date)
                && ! CustomerPause::where('customer_id', $customer->id)->covering($date)->exists();
            if (! $pairing) {
                throw ValidationException::withMessages(['taking' => 'এই গ্রাহকের কোনো গৃহিণী ঠিক করা নেই।']);
            }
            if (! $usual) {
                MealChoice::create([
                    'customer_id' => $customer->id, 'service_date' => $date, 'meal_slot' => $slot->value, 'choice' => 'extra',
                    'kitchen_id' => $pairing->kitchen_id, 'shahidar_id' => $pairing->shahidar_id,
                    'status' => 'handled', 'handled_at' => now(), 'handled_note' => $note,
                ]);
            }

            return;
        }
        MealChoice::updateOrCreate(
            ['customer_id' => $customer->id, 'service_date' => $date, 'meal_slot' => $slot->value],
            ['choice' => 'skip', 'wish' => null, 'menu_title' => null, 'kitchen_id' => $pairing?->kitchen_id, 'shahidar_id' => $pairing?->shahidar_id,
                'status' => 'handled', 'handled_at' => now(), 'handled_note' => $note],
        );
    }

    /** Books the box even on a full post: plates waiting for "খাবার তৈরি" are used first, then the post grows. */
    private function bookForced(Pairing $pairing, Post $post): Order
    {
        $plates = max(1, (int) $pairing->customer->plates);
        DB::transaction(function () use ($post, $plates) {
            $p = Post::whereKey($post->id)->lockForUpdate()->firstOrFail();
            $short = $plates - $p->plates_left;
            if ($short > 0) {
                $fromHeld = min($short, (int) $p->held_plates);
                $p->held_plates -= $fromHeld;
                $p->plates_left += $short;
                $p->plates_total += $short - $fromHeld;
                $p->save();
            }
        });

        return $this->planner->bookPick($pairing, $post->fresh());
    }

    private function logCustomer(Customer $customer, User $by, string $what, string $reason): void
    {
        Remark::create(['user_id' => $customer->user_id, 'body' => 'ব্যতিক্রম — '.$what.': '.$reason, 'created_by' => $by->id]);
        $who = self::by($by) === 'admin' ? 'দাওয়াত টিম' : 'এলাকা ম্যানেজার';
        Push::toUser($customer->user_id, $who.' আপনার খাবার বদলেছেন', $what.' — '.$reason, '/regular', 'override-'.$customer->id.'-'.md5($what));
    }

    private function tellManagers(Kitchen $kitchen, string $title, string $body, string $tag): void
    {
        Pairing::open()->where('kitchen_id', $kitchen->id)->whereNotNull('shahidar_id')->pluck('shahidar_id')->unique()
            ->each(fn ($id) => Push::toUser($id, $title, $body, '/shahidar', $tag));
    }

    private static function by(User $by): string
    {
        return ActForCook::role($by);
    }

    /** @return array{string, int} */
    private static function dish(string $title, int $pricePaisa): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title));
        if (mb_strlen($title) < 2) {
            throw ValidationException::withMessages(['title' => 'কী রান্না হবে লিখুন।']);
        }
        if ($pricePaisa < 100) {
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }

        return [mb_substr($title, 0, 100), $pricePaisa];
    }
}
