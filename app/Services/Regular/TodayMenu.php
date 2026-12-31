<?php

namespace App\Services\Regular;

use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenDayOff;
use App\Models\KitchenMenu;
use App\Models\MealChoice;
use App\Models\MenuNotice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Feed\FeedQuery;
use App\Services\Feed\FeedRadius;
use App\Services\Money\BoxCost;
use App\Services\Money\CustomerPrice;
use App\Services\Money\PayModes;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Support\BanglaSearch;
use App\Support\DhakaTime;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F61: "আজ কী রান্না" and the regular customer's answer.
 *
 * The cook (or a shahidar/admin for her, or her daily menu at 8 am) says what
 * she is cooking for a meal today. Her regular customers get a push and can say
 * "আজ খাব না" or "এই খাবার খাব না — অন্য কিছু চাই". Either way no box is booked
 * from her for that meal. The cook is never told; for "অন্য কিছু চাই" the
 * customer's shahidar and the admins are alerted and arrange other food.
 * No answer = booked as usual.
 */
class TodayMenu
{
    public const DAILY_MENU_AT = '08:00';

    public function __construct(private readonly BookingPlanner $planner) {}

    /** Says what is cooking for a meal today and tells the regular customers. */
    public function announce(Kitchen $kitchen, MealSlot $slot, string $title, string $source, ?User $by = null): MenuNotice
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title));
        if (mb_strlen($title) < 2) {
            throw ValidationException::withMessages(['title' => 'কী রান্না হবে লিখুন।']);
        }
        $today = BookingPlanner::today();
        $existing = MenuNotice::where('kitchen_id', $kitchen->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->first();
        if ($existing && $existing->title === $title) {
            return $existing;
        }

        $notice = MenuNotice::updateOrCreate(
            ['kitchen_id' => $kitchen->id, 'service_date' => $today, 'meal_slot' => $slot->value],
            ['title' => mb_substr($title, 0, 150), 'source' => $source, 'posted_by' => $by?->id],
        );

        foreach ($this->customersFor($kitchen, $slot) as $pairing) {
            Push::toUser(
                $pairing->customer->user_id,
                "আজ {$slot->label()}: {$title}",
                $existing ? 'আজকের রান্না বদলেছে। খাবেন? না খেলে অ্যাপে জানান।' : 'খাবেন? না খেলে অ্যাপে জানান — অন্য খাবারের ব্যবস্থা হবে।',
                '/regular',
                "menu-{$kitchen->id}-{$slot->value}",
            );
        }

        return $notice;
    }

    /** Today's notices of a kitchen, by meal. @return Collection<string, MenuNotice> */
    public static function noticesToday(Kitchen $kitchen): Collection
    {
        return MenuNotice::where('kitchen_id', $kitchen->id)->whereDate('service_date', BookingPlanner::today())->get()->keyBy(fn ($n) => $n->meal_slot->value);
    }

    /**
     * The customer's answer: 'eat' ("খাব" — the default, now said out loud; also undoes
     * an earlier no before booking), 'skip', or 'change' with what they want.
     */
    public function choose(Customer $customer, MealSlot $slot, string $choice, ?string $wish, User $by, ?int $postId = null): ?MealChoice
    {
        $today = BookingPlanner::today();
        $pairing = $customer->pairing()->with(['kitchen', 'shahidar'])->first();
        if (! $pairing || $customer->status !== CustomerStatus::Active || ! in_array($slot->value, $customer->meal_slots ?? [], true)) {
            throw ValidationException::withMessages(['meal_slot' => 'আজ এই বেলায় আপনার বুকিং নেই।']);
        }
        if ($choice === 'pick') {
            return $this->pick($customer->loadMissing('user'), $pairing, $slot, (int) $postId);
        }
        if ($choice === 'change' && mb_strlen(trim((string) $wish)) < 2) {
            throw ValidationException::withMessages(['wish' => 'কী খেতে চান লিখুন, যেমন "মাছ ছাড়া কিছু" বা "শুধু ডাল-ভাত"।']);
        }

        $result = DB::transaction(function () use ($customer, $slot, $choice, $wish, $today, $pairing) {
            $order = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)
                ->where('meal_slot', $slot->value)->latest('id')->lockForUpdate()->first();
            $existing = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->first();

            if ($choice === 'eat' && $existing?->choice === 'pick') {
                throw ValidationException::withMessages(['meal_slot' => 'আজ এই বেলায় আপনি অন্য গৃহিণীর খাবার নিয়েছেন। বদলাতে এলাকা ম্যানেজারকে ফোন করুন।']);
            }
            if ($choice === 'eat') {
                // A box cancelled by an earlier "no" cannot come back from here.
                if ($order && $order->status === OrderStatus::Cancelled && $existing && $existing->choice !== 'eat') {
                    throw ValidationException::withMessages(['meal_slot' => 'আজকের বক্স আগেই বাতিল হয়েছে। খেতে চাইলে এলাকা ম্যানেজারকে ফোন করুন।']);
                }
                if ($order && ! in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking, OrderStatus::Cancelled], true)) {
                    return $existing; // already on the way: nothing to say
                }
            }

            if ($choice !== 'eat' && $order && ! in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking, OrderStatus::Cancelled], true)) {
                throw ValidationException::withMessages(['meal_slot' => 'খাবার আগেই রওনা হয়ে গেছে। এলাকা ম্যানেজারকে ফোন করুন।']);
            }
            if ($choice !== 'eat' && $order && $order->status !== OrderStatus::Cancelled) {
                $this->planner->cancel($order, 'customer', $choice === 'skip' ? 'গ্রাহক: আজ খাবেন না' : 'গ্রাহক: এই খাবার খাবেন না');
            }

            $notice = MenuNotice::where('kitchen_id', $pairing->kitchen_id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->first();

            return MealChoice::updateOrCreate(
                ['customer_id' => $customer->id, 'service_date' => $today, 'meal_slot' => $slot->value],
                [
                    'choice' => $choice,
                    'wish' => $choice === 'change' ? mb_substr(trim((string) $wish), 0, 300) : null,
                    'menu_title' => $notice?->title ?? $order?->title,
                    'kitchen_id' => $pairing->kitchen_id,
                    'shahidar_id' => $pairing->shahidar_id,
                    'status' => 'open',
                    'handled_by' => null,
                    'handled_at' => null,
                    'handled_note' => null,
                ],
            );
        });

        if ($choice === 'eat') {
            // Back on (or still on): book now if the cook has already posted.
            $this->planner->bookLate($customer);
        } elseif ($result && in_array($result->choice, ['change', 'skip'], true) && ($result->wasRecentlyCreated || $result->wasChanged(['choice', 'wish', 'status']))) {
            $this->alert($result->loadMissing('customer.user'));
        }

        return $result;
    }

    /**
     * F85: other cooks' food near the customer for this meal today, to pick from instead.
     * Filters: q (dish name), tags (slugs), max price (paisa), sort (near | cheap).
     *
     * @param  array{q?: ?string, tags?: list<string>, max_paisa?: ?int, sort?: ?string}  $filters
     * @return Collection<int, Post>
     */
    public function nearby(Customer $customer, MealSlot $slot, array $filters = []): Collection
    {
        $customer->loadMissing(['area', 'pairing']);
        $origin = $customer->location ?? $customer->area?->center;
        if (! $origin) {
            return collect();
        }
        $q = trim((string) ($filters['q'] ?? ''));
        $tags = array_values(array_filter((array) ($filters['tags'] ?? [])));

        $query = (new FeedQuery($origin, FeedRadius::ThreeKm, $slot))->query()
            ->where('published_at', '>=', DhakaTime::startOfDay())
            ->where('plates_left', '>=', max(1, (int) $customer->plates))
            ->when($customer->pairing?->kitchen_id, fn ($q2, $id) => $q2->where('posts.kitchen_id', '!=', $id))
            ->when($q !== '', fn ($q2) => $q2->where(function ($w) use ($q) {
                $w->where('posts.title', 'like', '%'.$q.'%')->orWhere('posts.note', 'like', '%'.$q.'%')
                    ->orWhereHas('kitchen', fn ($k) => $k->where('display_name', 'like', '%'.$q.'%'));
                // F152: "bhuna khichuri" finds "ভুনা খিচুড়ি", "rahima" finds রহিমা's kitchen.
                $isFirst = false;
                BanglaSearch::whereSoundsLike($w, 'title', $q, $isFirst);
                BanglaSearch::whereSoundsLike($w, 'kitchen.display_name', $q, $isFirst);
            }))
            ->when($tags, fn ($q2) => $q2->whereHas('tags', fn ($t) => $t->whereIn('slug', $tags), '>=', count($tags)))
            ->when(isset($filters['max_paisa']), fn ($q2) => $q2->where('price_paisa', '<=', (int) $filters['max_paisa'])); // ≤ 0: nothing fits
        if (($filters['sort'] ?? 'near') === 'cheap') {
            $query->reorder()->orderBy('price_paisa')->orderBy('distance_m');
        }

        return $query->limit(60)->get();
    }

    /** F85: books the picked post instead of her cook's food today; her cook is not told. */
    private function pick(Customer $customer, Pairing $pairing, MealSlot $slot, int $postId): MealChoice
    {
        $post = $this->nearby($customer, $slot)->firstWhere('id', $postId);
        if (! $post) {
            throw ValidationException::withMessages(['post_id' => 'এই খাবারটা এখন আর পাওয়া যাচ্ছে না। আরেকটা বেছে নিন।']);
        }
        $today = BookingPlanner::today();

        $choice = DB::transaction(function () use ($customer, $pairing, $slot, $post, $today) {
            $orders = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)
                ->where('meal_slot', $slot->value)->lockForUpdate()->get();
            if ($orders->contains(fn (Order $o) => ! in_array($o->status, [OrderStatus::Booked, OrderStatus::Asking, OrderStatus::Cancelled], true))) {
                throw ValidationException::withMessages(['meal_slot' => 'খাবার আগেই রওনা হয়ে গেছে। এলাকা ম্যানেজারকে ফোন করুন।']);
            }
            foreach ($orders->where('status', '!=', OrderStatus::Cancelled) as $o) {
                $this->planner->cancel($o, 'customer', 'গ্রাহক: অন্য গৃহিণীর খাবার নিয়েছেন');
            }
            $order = $this->planner->bookPick($pairing, $post);
            $notice = MenuNotice::where('kitchen_id', $pairing->kitchen_id)->whereDate('service_date', $today)->where('meal_slot', $slot->value)->first();

            return MealChoice::updateOrCreate(
                ['customer_id' => $customer->id, 'service_date' => $today, 'meal_slot' => $slot->value],
                [
                    'choice' => 'pick', 'wish' => null, 'menu_title' => $notice?->title,
                    'kitchen_id' => $pairing->kitchen_id, 'shahidar_id' => $pairing->shahidar_id,
                    'post_id' => $post->id, 'order_id' => $order->id,
                    'status' => 'handled', 'handled_by' => null, 'handled_at' => now(), 'handled_note' => null,
                ],
            );
        });

        $order = $choice->order;
        $name = $customer->user->name ?: $customer->user->phone;
        // F188: Customer Experience hears of it (nothing to arrange — the box is booked).
        CxIssues::raise('pick', "{$name} আজ অন্য গৃহিণীর খাবার নিলেন", "{$slot->label()}: {$post->title} — {$post->kitchen->display_name} (বক্স {$order->code()})।", [
            'meal_choice_id' => $choice->id, 'customer_id' => $customer->id, 'kitchen_id' => $post->kitchen_id, 'order_id' => $order->id,
            'service_date' => $today, 'meal_slot' => $slot->value,
        ], open: false);
        Push::toUser($post->kitchen->user_id, "নতুন বক্স {$order->code()} · {$slot->label()}", "আপনার \"{$post->title}\" থেকে একজন নিয়মিত গ্রাহক নিলেন। এলাকা ম্যানেজার এসে নেবেন।", '/cook', 'order-'.$order->id);

        return $choice;
    }

    /** F188: "আজ নেব না" and "অন্য কিছু চাই" go to Customer Experience at once (no longer the area manager). */
    private function alert(MealChoice $c): void
    {
        $name = $c->customer->user->name ?: $c->customer->user->phone;
        if ($c->choice === 'skip') {
            CxIssues::forChoice($c, 'skip', "{$name} আজ {$c->meal_slot->food()} খাবেন না", ($c->menu_title ? "রান্না: {$c->menu_title}। " : '').'বক্স বাতিল হয়েছে।');

            return;
        }
        CxIssues::forChoice($c, 'change', "{$name} আজ {$c->meal_slot->food()} এই খাবার খাবেন না",
            ($c->menu_title ? "রান্না: {$c->menu_title}। " : '')."চান: {$c->wish}। ফোন করে অন্য খাবারের ব্যবস্থা করুন।");
    }

    /** "ব্যবস্থা হয়েছে": the shahidar or an admin sorted it out. */
    public function handle(MealChoice $choice, User $by, ?string $note): MealChoice
    {
        abort_unless($choice->choice === 'change', 422);
        $choice->forceFill([
            'status' => 'handled',
            'handled_by' => $by->id,
            'handled_at' => now(),
            'handled_note' => filled($note) ? mb_substr(trim($note), 0, 300) : null,
        ])->save();

        if ($by->id !== $choice->shahidar_id) {
            Push::toUser($choice->shahidar_id, 'ব্যবস্থা হয়ে গেছে', ($choice->customer->user->name ?? '').': '.($note ?: 'দাওয়াত টিম ব্যবস্থা করেছে।'), '/shahidar', 'meal-choice-'.$choice->id);
        }
        if ($by->hasRole(Roles::SHAHIDAR) && ! $by->hasRole(Roles::ADMIN)) {
            User::role(Roles::ADMIN)->pluck('id')->each(fn ($id) => Push::toUser($id, 'এলাকা ম্যানেজার ব্যবস্থা করেছেন', ($choice->customer->user->name ?? '').': '.($note ?: 'ব্যবস্থা হয়েছে।'), '/admin', 'meal-choice-'.$choice->id));
        }

        return $choice;
    }

    /** Today's "অন্য কিছু চাই" requests, open first. */
    public static function requestsToday(?User $shahidar = null): Collection
    {
        return MealChoice::where('choice', 'change')->whereDate('service_date', BookingPlanner::today())
            ->when($shahidar, fn ($query) => $query->where('shahidar_id', $shahidar->id))
            ->with(['customer.user', 'customer.area', 'kitchen', 'handler'])
            ->orderByRaw("status = 'handled'")->latest('id')->get();
    }

    /** 8 am: cooks with a daily menu for today announce it, unless they already did or are off. */
    public function runDailyMenus(?Carbon $now = null): int
    {
        $now = ($now ?? now())->copy()->timezone(DhakaTime::TZ);
        if ($now->format('H:i') < self::DAILY_MENU_AT) {
            return 0;
        }
        $n = 0;
        KitchenMenu::where('active', true)->with('kitchen')->get()
            ->filter(fn (KitchenMenu $m) => in_array($now->dayOfWeek, array_map('intval', $m->weekdays), true) && $m->kitchen?->isApproved())
            ->each(function (KitchenMenu $m) use (&$n) {
                $slot = $m->meal_slot;
                $already = MenuNotice::where('kitchen_id', $m->kitchen_id)->whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value)->exists();
                $off = KitchenDayOff::where('kitchen_id', $m->kitchen_id)->whereDate('date', BookingPlanner::today())->where('meal_slot', $slot->value)->exists();
                if (! $already && ! $off && $this->customersFor($m->kitchen, $slot)->isNotEmpty()) {
                    $this->announce($m->kitchen, $slot, $m->title, 'daily_menu');
                    $n++;
                }
            });

        return $n;
    }

    /** Regular customers of this cook who eat this meal today (not paused). */
    private function customersFor(Kitchen $kitchen, MealSlot $slot): Collection
    {

        return Pairing::open()->where('kitchen_id', $kitchen->id)
            ->whereHas('customer', fn ($query) => $query->where('status', CustomerStatus::Active))
            ->with('customer')->get()
            ->filter(fn (Pairing $p) => in_array($slot->value, $p->customer->meal_slots ?? [], true)
                && $p->customer->takesOn(BookingPlanner::today()));
    }

    /**
     * For the customer's app: each meal today, what is cooking and their answer.
     *
     * @return list<array>
     */
    public function forCustomer(Customer $customer): array
    {
        $pairing = $customer->pairing()->first();
        if (! $pairing || $customer->status !== CustomerStatus::Active) {
            return [];
        }
        $today = BookingPlanner::today();
        if (! $customer->takesOn($today)) {
            return [];
        }
        $notices = MenuNotice::where('kitchen_id', $pairing->kitchen_id)->whereDate('service_date', $today)->get()->keyBy(fn ($n) => $n->meal_slot->value);
        $choices = MealChoice::where('customer_id', $customer->id)->whereDate('service_date', $today)->with(['post.kitchen'])->get()->keyBy(fn ($c) => $c->meal_slot->value);
        $orders = Order::where('customer_id', $customer->id)->whereDate('service_date', $today)->get()->keyBy(fn ($o) => $o->meal_slot->value);

        $rows = [];
        foreach (MealSlot::cases() as $slot) {
            if (! in_array($slot->value, $customer->meal_slots ?? [], true)) {
                continue;
            }
            $order = $orders->get($slot->value);
            $choice = $choices->get($slot->value);
            $title = $notices->get($slot->value)?->title ?? ($order?->post_id ? $order->title : null);
            $rows[] = [
                'slot' => $slot->value,
                'label' => $slot->label(),
                'title' => $title,
                // No answer = eats (the default); 'confirmed' when they said "খাব" themselves.
                'choice' => $choice?->choice === 'extra' ? 'eat' : ($choice?->choice ?? 'eat'),
                'confirmed' => $choice?->choice === 'eat',
                'wish' => $choice?->wish,
                // F85: the other cook's food they picked instead.
                'picked' => $choice?->choice === 'pick' && $choice->post ? [
                    'title' => $choice->post->title,
                    'kitchen' => $choice->post->kitchen?->display_name,
                    'price_paisa' => PayModes::flatFor($customer) ?? (int) $choice->post->price_paisa + CustomerPrice::deliveryFor($customer, $choice->post->kitchen) + BoxCost::customerPerPlate(), // F215; F262
                ] : null,
                'handled' => $choice?->status === 'handled',
                'handled_note' => $choice?->status === 'handled' ? $choice->handled_note : null,
                // Can still answer until the box leaves the cook.
                'can_choose' => ! $order || in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking, OrderStatus::Cancelled], true),
                // A box already cancelled cannot come back; "খাব" only undoes an answer given before booking.
                'can_undo' => $choice?->choice === 'pick' ? false : ($choice?->choice !== 'eat' && $choice !== null ? ! ($order && $order->status === OrderStatus::Cancelled) : true),
            ];
        }

        return $rows;
    }
}
