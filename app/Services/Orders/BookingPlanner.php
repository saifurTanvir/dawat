<?php

namespace App\Services\Orders;

use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Jobs\SendOrderSms;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\KitchenDayOff;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Services\Cx\CxIssues;
use App\Services\Money\BoxCost;
use App\Services\Money\CustomerPrice;
use App\Services\Money\Offers;
use App\Services\Money\PayModes;
use App\Services\Otp\OtpPurpose;
use App\Services\Push\Push;
use App\Services\Regular\OfficeDrops;
use App\Services\Settings\Cutoffs;
use App\Support\DhakaTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * F26: turns standing bookings into today's orders. A cook's post first fills
 * her paired customers' plates; only what is left goes to the public feed.
 */
class BookingPlanner
{
    /**
     * F162: set while the morning post from last night's menu is made — customers saw the
     * price the night before and could say no, so nobody is asked again (no F30 ask).
     */
    public static bool $priceSeenNightBefore = false;

    /** Today's date in Dhaka, Y-m-d. */
    public static function today(): string
    {
        return now(DhakaTime::TZ)->toDateString();
    }

    /**
     * Pairings that should get a box from this cook for this meal today and
     * do not have one yet (booked, cancelled or otherwise).
     *
     * @return Collection<int, Pairing>
     */
    public function expected(Kitchen $kitchen, MealSlot $slot, ?string $date = null): Collection
    {
        $date ??= self::today();
        // F176: a day the admin or area manager added by hand, outside their days.
        $extra = MealChoice::whereDate('service_date', $date)->where('meal_slot', $slot->value)->where('choice', 'extra')->pluck('customer_id')->all();

        return Pairing::open()
            ->where('kitchen_id', $kitchen->id)
            ->whereHas('customer', fn ($q) => $q->where('status', CustomerStatus::Active))
            ->with(['customer.user', 'customer.area'])
            ->get()
            ->filter(fn (Pairing $p) => in_array($p->customer_id, $extra, true) || (in_array($slot->value, $p->customer->meal_slots, true)
                && $p->customer->takesOn($date)))
            ->reject(fn (Pairing $p) => ! in_array($p->customer_id, $extra, true) && CustomerPause::where('customer_id', $p->customer_id)->covering($date)->exists())
            // F61: said "আজ খাব না" or "এই খাবার খাব না" for this meal.
            ->reject(fn (Pairing $p) => MealChoice::where('customer_id', $p->customer_id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->whereIn('choice', ['skip', 'change', 'pick'])->exists())
            ->reject(fn (Pairing $p) => Order::where('customer_id', $p->customer_id)
                ->whereDate('service_date', $date)->where('meal_slot', $slot->value)->exists())
            ->values();
    }

    public function bookedPlates(Kitchen $kitchen, MealSlot $slot): int
    {
        return (int) $this->expected($kitchen, $slot)->sum(fn (Pairing $p) => $p->customer->plates);
    }

    /**
     * Inside PublishPost's transaction: books today's boxes on this post and
     * leaves the rest for the feed. Refuses a post with too few plates.
     *
     * @return Collection<int, Order>
     */
    public function bookForPost(Post $post): Collection
    {
        $pairings = $this->expected($post->kitchen, $post->meal_slot);
        $needed = (int) $pairings->sum(fn (Pairing $p) => $p->customer->plates);

        if ($needed > $post->plates_total) {
            throw ValidationException::withMessages([
                'plates_total' => 'আজ নিয়মিত গ্রাহকদের বুকিং '.Order::banglaDigits($needed).' প্লেট। অন্তত এতগুলো প্লেট দিন।',
            ]);
        }

        $orders = $pairings->map(fn (Pairing $p) => $this->bookOne($p, $post));

        if ($needed > 0) {
            $post->plates_left = $post->plates_total - $needed;
            if ($post->plates_left === 0) {
                $post->status = PostStatus::SoldOut;
            }
            $post->save();
        }

        return $orders;
    }

    /** One customer's box from a post: booked, or held while they are asked about a higher price (F30). */
    private function bookOne(Pairing $p, Post $post): Order
    {
        // F121: the limit is in the price the customer sees, delivery inside.
        $limit = CustomerPrice::limitFor($p->customer, $post->kitchen); // F262: none for a flat-price customer
        // Owner (19 Dec): an offer they have today counts — the price they would pay after it is what is weighed.
        $off = $limit === null ? 0 : Offers::customerOffOn($p->customer, self::today(), (int) $post->price_paisa,
            CustomerPrice::deliveryFor($p->customer, $post->kitchen), BoxCost::customerPerPlate());
        $ask = ! self::$priceSeenNightBefore && $limit !== null && $post->price_paisa - $off > $limit;

        return $this->createOrder($p, $post->meal_slot, $ask ? OrderStatus::Asking : OrderStatus::Booked, [
            'post_id' => $post->id,
            'title' => $post->title,
            'food_paisa' => $post->price_paisa * $p->customer->plates,
            'ask_until' => $ask ? now()->addMinutes(Cutoffs::number('price_ask_minutes', $p->customer)) : null,
        ]);
    }

    /**
     * F85: the customer picked another cook's post for today: a box from it, through
     * the customer's own shahidar, at that post's price. The post's plates go down.
     */
    public function bookPick(Pairing $pairing, Post $post): Order
    {
        return DB::transaction(function () use ($pairing, $post) {
            $post = Post::whereKey($post->id)->lockForUpdate()->firstOrFail();
            $plates = $pairing->customer->plates;
            if ($post->plates_left < $plates) {
                throw ValidationException::withMessages(['post_id' => 'এই খাবার এইমাত্র শেষ হয়ে গেছে। আরেকটা বেছে নিন।']);
            }
            $fields = [
                'kitchen_id' => $post->kitchen_id,
                'post_id' => $post->id,
                'title' => $post->title,
                'food_paisa' => $post->price_paisa * $plates,
            ];
            // One box per customer per meal a day: her cancelled box is reused for the new cook.
            $old = Order::where('customer_id', $pairing->customer_id)->whereDate('service_date', self::today())
                ->where('meal_slot', $post->meal_slot->value)->lockForUpdate()->first();
            if ($old && $old->status !== OrderStatus::Cancelled) {
                throw ValidationException::withMessages(['meal_slot' => 'আজকের বক্স আগে বাতিল করুন।']);
            }
            if ($old) {
                $code = (string) random_int(1000, 9999);
                $old->forceFill($fields + [
                    'status' => OrderStatus::Booked, 'cancelled_by' => null, 'cancel_reason' => null, 'ask_until' => null,
                    'plates' => $plates, 'shahidar_id' => $pairing->shahidar_id,
                    'delivery_fee_paisa' => CustomerPrice::orderDelivery($pairing->customer, $post->kitchen, $plates),
                    'delivery_code_hash' => Hash::make($code),
                    'delivery_code' => $code,
                ])->save();
                SendOrderSms::dispatch($old->id, OtpPurpose::OrderBooked, $code)->afterCommit();
                $order = $old;
            } else {
                $order = $this->createOrder($pairing, $post->meal_slot, OrderStatus::Booked, $fields);
            }
            $post->plates_left -= $plates;
            if ($post->plates_left === 0) {
                $post->status = PostStatus::SoldOut;
            }
            $post->save();

            return $order;
        });
    }

    /** Today's live post of this cook for this meal that still has plates on the feed. */
    private function livePost(Kitchen $kitchen, MealSlot $slot, bool $lock = false): ?Post
    {
        return Post::where('kitchen_id', $kitchen->id)->where('meal_slot', $slot->value)
            ->where('status', PostStatus::Live)->where('available_until', '>', now())
            ->where('published_at', '>=', DhakaTime::startOfDay())
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->latest('id')->first();
    }

    /**
     * F45: a customer paired (or whose booking changed) after the cook posted
     * today gets a box from that post at once, if enough plates are left.
     *
     * @return Collection<int, Order>
     */
    public function bookLate(Customer $customer): Collection
    {
        $customer->refresh();
        $pairing = $customer->pairing()->with(['customer.user', 'customer.area', 'kitchen'])->first();
        if (! $pairing || $customer->status !== CustomerStatus::Active) {
            return collect();
        }

        $made = collect();
        foreach (MealSlot::cases() as $slot) {
            $order = DB::transaction(function () use ($pairing, $slot) {
                if (! $this->expected($pairing->kitchen, $slot)->contains('id', $pairing->id)) {
                    return null;
                }
                $post = $this->livePost($pairing->kitchen, $slot, lock: true);
                if (! $post || $post->plates_left < $pairing->customer->plates) {
                    return null;
                }
                $order = $this->bookOne($pairing, $post);
                $post->plates_left -= $pairing->customer->plates;
                if ($post->plates_left === 0) {
                    $post->status = PostStatus::SoldOut;
                }
                $post->save();

                return $order;
            });
            if ($order) {
                // The post's summary (F44) went out before this customer joined: tell the shahidar now.
                Push::toUser($pairing->shahidar_id, "নতুন বক্স {$order->code()} · {$slot->label()}",
                    "{$pairing->kitchen->display_name} থেকে {$pairing->customer->user->name}-এর জন্য (পোস্টের পরে জুটি)।", '/shahidar', "order-{$order->id}");
                // …and the cook, whose plate it is now (she might have given it to someone else).
                SendOrderSms::dispatch($order->id, OtpPurpose::CookLateBooking, '', 'cook')->afterCommit();
                $made->push($order);
            }
        }

        return $made;
    }

    /**
     * F45: for each meal of the customer's booking, what happens today and,
     * when there is no box, why.
     *
     * @return list<array{slot: string, label: string, line: string, ok: bool, can_book: bool}>
     */
    public function todayReasons(Customer $customer): array
    {
        $today = self::today();
        $pairing = $customer->pairing()->with('kitchen')->first();
        $rows = [];

        foreach (MealSlot::cases() as $slot) {
            if (! in_array($slot->value, $customer->meal_slots ?? [], true)) {
                continue;
            }
            $order = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->latest('id')->first();
            $post = $pairing ? $this->livePost($pairing->kitchen, $slot) : null;
            $canBook = false;

            $line = match (true) {
                $order !== null => 'বক্স '.$order->code().' · '.($order->cancelled_by === 'cook' ? 'আজ রান্না নেই' : $order->status->label())
                    .($order->status === OrderStatus::Cancelled && $order->cancel_reason ? ' ('.$order->cancel_reason.')' : ''),
                $customer->status !== CustomerStatus::Active => 'গ্রাহক এখন "'.$customer->status->getLabel().'" — জুটি চালু নেই',
                $pairing === null => 'জুটি বাঁধা হয়নি',
                ! $customer->takesOn($today) => 'আজ বুকিংয়ের দিন না',
                CustomerPause::where('customer_id', $customer->id)->covering($today)->exists() => 'আজ বিরতিতে আছেন',
                ($choice = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->whereIn('choice', ['skip', 'change'])->first()) !== null => $choice->choice === 'skip' ? 'আজ খাবেন না বলেছেন' : 'এই খাবার খাবেন না বলেছেন'.($choice->status === 'handled' ? ' — অন্য খাবারের ব্যবস্থা হয়েছে' : ' — এলাকা ম্যানেজার ব্যবস্থা করছেন'),
                KitchenDayOff::where('kitchen_id', $pairing->kitchen_id)->whereDate('date', $today)->where('meal_slot', $slot->value)->exists() => 'গৃহিণী আজ এই বেলায় রাঁধছেন না',
                $post !== null && $post->plates_left < $customer->plates => 'পোস্ট এসেছে, কিন্তু ফিডে যথেষ্ট প্লেট বাকি নেই ('.Order::banglaDigits((string) $post->plates_left).' বাকি)',
                $post !== null => (function () use (&$canBook) {
                    $canBook = true;

                    return 'পোস্ট এসেছে, এখনো বক্স হয়নি — এখন বুক করা যায়';
                })(),
                default => 'গৃহিণী এখনো পোস্ট দেননি',
            };

            $rows[] = ['slot' => $slot->value, 'label' => $slot->label(), 'line' => $line, 'ok' => $order !== null && $order->status !== OrderStatus::Cancelled, 'can_book' => $canBook];
        }

        return $rows;
    }

    /**
     * The cook is not cooking this meal today: record it and tell the customers.
     *
     * @return Collection<int, Order>
     */
    public function cookOff(Kitchen $kitchen, MealSlot $slot): Collection
    {
        // F43: also stops today's daily-menu post for this meal.
        KitchenDayOff::firstOrCreate(['kitchen_id' => $kitchen->id, 'date' => self::today(), 'meal_slot' => $slot->value]);

        $orders = DB::transaction(fn () => $this->expected($kitchen, $slot)->map(
            fn (Pairing $p) => $this->createOrder($p, $slot, OrderStatus::Cancelled, [
                'cancelled_by' => 'cook',
                'cancel_reason' => 'আজ রান্না নেই',
            ])
        ));
        // F188: Customer Experience arranges these customers' food.
        if ($orders->isNotEmpty()) {
            $names = $orders->map(fn (Order $o) => $o->customer?->user?->name ?: $o->customer?->user?->phone)->filter()->implode(', ');
            CxIssues::raise('cook_off', "{$kitchen->display_name} আজ {$slot->of()} খাবার দেবেন না",
                Order::banglaDigits((string) $orders->count()).' জন গ্রাহকের খাবার আসছে না: '.$names, [
                    'kitchen_id' => $kitchen->id, 'service_date' => self::today(), 'meal_slot' => $slot->value,
                ]);
        }

        return $orders;
    }

    /** F30: the customer (or their shahidar) says yes to today's higher price. */
    public function accept(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== OrderStatus::Asking) {
                throw ValidationException::withMessages(['order' => 'এই বক্সের উত্তর আগেই দেওয়া হয়েছে বা সময় শেষ।']);
            }
            $code = (string) random_int(1000, 9999);
            $order->forceFill([
                'status' => OrderStatus::Booked,
                'ask_until' => null,
                'delivery_code_hash' => Hash::make($code),
                'delivery_code' => $code,
                // F180: an office box keeps its trip's share; a home box its own trip.
                'delivery_fee_paisa' => $order->office_drop_id ? $order->delivery_fee_paisa : CustomerPrice::orderDelivery($order->customer, $order->kitchen, (int) $order->plates),
            ])->save();

            // F37: always queued: a free push goes out; the SMS only when ORDER_SMS_ENABLED.
            SendOrderSms::dispatch($order->id, OtpPurpose::OrderBooked, $code)->afterCommit();
            self::priceIssue($order, 'দামে রাজি: '.($order->customer?->user?->name ?: 'গ্রাহক').'-এর '.$order->meal_slot->of().' বক্স বুক হয়েছে', 'আটকে থাকা বক্স এখন বুক।', open: false); // F225

            return $order;
        });
    }

    /** F30: nobody answered in time; the plates go back to the feed. */
    public function expireAsks(): int
    {
        $count = 0;
        Order::where('status', OrderStatus::Asking)->where('ask_until', '<=', now())->get()
            ->each(function (Order $o) use (&$count) {
                $this->cancel($o, 'system', 'দামের উত্তর আসেনি');
                // F225: the meal did not go because of its price — Customer Experience deals with it first.
                self::priceIssue($o, 'দামের কারণে খাবার যায়নি: '.($o->customer?->user?->name ?: 'গ্রাহক').'-এর আজ '.$o->meal_slot->of(),
                    'প্লেট '.self::taka($o).', সীমা '.($o->customer ? self::limitText($o->customer) : '—').'। উত্তর আসেনি, বক্স বাতিল হয়ে প্লেট ফিডে গেছে। ফোন করুন — অন্য গৃহিণীর খাবার, অফার, বা সীমা বদলানো।');
                $count++;
            });

        return $count;
    }

    /** "আজ না": before pickup the plates go back to the public feed. */
    public function cancel(Order $order, string $by, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($order, $by, $reason) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking], true)) {
                throw ValidationException::withMessages(['order' => 'খাবার পিকআপ হয়ে গেছে বা আগেই বাতিল, এখন আর বাদ দেওয়া যাবে না।']);
            }

            $order->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_by' => $by, 'cancel_reason' => $reason, 'ask_until' => null])->save();

            $post = $order->post_id ? Post::whereKey($order->post_id)->lockForUpdate()->first() : null;
            if ($post && $post->hold_until_ready) {
                // F162: not on the feed yet — the plate waits for "খাবার তৈরি" with the rest.
                $post->held_plates += $order->plates;
                $post->save();
            } elseif ($post && in_array($post->status, [PostStatus::Live, PostStatus::SoldOut], true) && $post->available_until->isFuture()) {
                $post->plates_left = min($post->plates_total, $post->plates_left + $order->plates);
                $post->status = PostStatus::Live;
                $post->save();
            }

            return $order;
        });
    }

    /** Adds days off; a not-yet-picked box inside them is cancelled. */
    public function pause(Customer $customer, string $from, string $to, ?int $by = null, ?string $reason = null): CustomerPause
    {
        $today = self::today();
        $max = (int) config('dawat.orders.max_pause_days', 60);
        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to), false);
        if ($from < $today || $days < 0 || $days > $max) {
            throw ValidationException::withMessages(['starts_on' => 'আজ বা পরের তারিখ দিন, সর্বোচ্চ '.Order::banglaDigits($max).' দিন।']);
        }

        return DB::transaction(function () use ($customer, $from, $to, $by, $reason) {
            $pause = $customer->pauses()->create(['starts_on' => $from, 'ends_on' => $to, 'reason' => $reason, 'created_by' => $by]);

            $customer->orders()->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])
                ->whereDate('service_date', '>=', $from)->whereDate('service_date', '<=', $to)
                ->get()->each(fn (Order $o) => $this->cancel($o, 'customer', 'বিরতি'));

            return $pause;
        });
    }

    private function createOrder(Pairing $pairing, MealSlot $slot, OrderStatus $status, array $extra): Order
    {
        $date = self::today();
        $code = $status === OrderStatus::Booked ? (string) random_int(1000, 9999) : '';

        for ($attempt = 0; ; $attempt++) {
            try {
                $order = Order::create([
                    'service_date' => $date,
                    'seq' => (int) Order::whereDate('service_date', $date)->lockForUpdate()->max('seq') + 1,
                    'meal_slot' => $slot,
                    'kitchen_id' => $pairing->kitchen_id,
                    'customer_id' => $pairing->customer_id,
                    'shahidar_id' => $pairing->shahidar_id,
                    'pairing_id' => $pairing->id,
                    'plates' => $pairing->customer->plates,
                    'delivery_fee_paisa' => $status === OrderStatus::Booked ? CustomerPrice::orderDelivery($pairing->customer, $pairing->kitchen, (int) $pairing->customer->plates) : 0,
                    'status' => $status,
                    'delivery_code_hash' => $code !== '' ? Hash::make($code) : null,
                    'delivery_code' => $code !== '' ? $code : null,
                    ...$extra,
                ]);
                break;
            } catch (QueryException $e) {
                // Two cooks posting at the same moment can race for a number.
                if ($attempt >= 4 || ! str_contains($e->getMessage(), 'orders_service_date_seq_unique')) {
                    throw $e;
                }
            }
        }

        // F68: an office employee's box goes in the office's drop.
        if ($pairing->customer->company_id) {
            app(OfficeDrops::class)->attach($order->setRelation('customer', $pairing->customer));
        }

        // F37: always queued: a free push goes out; the SMS only when ORDER_SMS_ENABLED.
        $purpose = match ($status) {
            OrderStatus::Booked => OtpPurpose::OrderBooked,
            OrderStatus::Asking => OtpPurpose::PriceAsk,
            default => OtpPurpose::CookOff,
        };
        SendOrderSms::dispatch($order->id, $purpose, $code)->afterCommit();
        if ($status === OrderStatus::Asking) {
            self::priceIssue($order, 'দাম সীমার বেশি: '.($pairing->customer->user?->name ?: 'গ্রাহক').'-এর আজ '.$slot->of().' বক্স আটকে',
                'আজকের প্লেট '.self::taka($order).', গ্রাহকের সীমা '.self::limitText($pairing->customer).'। গ্রাহক অ্যাপে উত্তর দেননি — ফোন করে রাজি করান, অফার দিন, বা অন্য ব্যবস্থা করুন। '
                .($order->ask_until ? Order::banglaDigits($order->ask_until->tz('Asia/Dhaka')->format('g:i')).'-এর মধ্যে উত্তর না এলে বক্স বাতিল হবে।' : ''));
        }

        return $order;
    }

    /** F225 */
    private static function priceIssue(Order $order, string $title, string $body, bool $open = true): void
    {
        $order->loadMissing('customer.user');
        // Owner (1 Jan): a flat-price customer's meal is never held up by its price.
        if ($order->customer && ($open === false || PayModes::flatFor($order->customer) === null)) {
            CxIssues::price($order->customer, $order->service_date->toDateString(), $order->meal_slot, $title, $body, $order->id, $order->kitchen_id, $open);
        }
    }

    private static function taka(Order $order): string
    {
        return '৳'.Order::banglaDigits((string) intdiv(intdiv($order->totalPaisa(), max(1, (int) $order->plates)), 100));
    }

    private static function limitText(Customer $c): string
    {
        return $c->max_price_paisa ? '৳'.Order::banglaDigits((string) intdiv($c->max_price_paisa, 100)) : '—';
    }
}
