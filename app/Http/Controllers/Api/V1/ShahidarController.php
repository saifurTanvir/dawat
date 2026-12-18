<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\PublishPost;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Post\PostForCookRequest;
use App\Models\Bill;
use App\Models\CookMenu;
use App\Models\Kitchen;
use App\Models\MealChoice;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\Sticker;
use App\Models\User;
use App\Services\Delivery\FirstVisitPin;
use App\Services\Images\UnreadablePhotoException;
use App\Services\Kitchens\CookDay;
use App\Services\Kitchens\CookPickupNotice;
use App\Services\Money\CookFees;
use App\Services\Money\DoorPayouts;
use App\Services\Orders\Billing;
use App\Services\Orders\BookingPlanner;
use App\Services\Orders\BoxLabels;
use App\Services\Orders\Delivery;
use App\Services\Orders\MealPhase;
use App\Services\Orders\Settlements;
use App\Services\Posts\PlateSplit;
use App\Services\Posts\PostForCook;
use App\Services\Regular\OfficeDrops;
use App\Services\Regular\OfficeRounds;
use App\Services\Regular\TodayMenu;
use App\Services\Settings\Cutoffs;
use App\Support\BnDate;
use App\Support\ContactHours;
use App\Support\DhakaTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * F27: a shahidar's day. Only their own customers' boxes; they see the cook's
 * pickup address and the customer's delivery address because it is their job.
 */
class ShahidarController extends Controller
{
    public function __construct(
        private readonly BookingPlanner $planner,
        private readonly Delivery $delivery,
        private readonly Settlements $money,
    ) {}

    /** GET /api/v1/shahidar/today */
    public function today(Request $request): JsonResponse
    {
        $me = $request->user();
        $orders = Order::where('shahidar_id', $me->id)
            ->whereDate('service_date', BookingPlanner::today())
            ->with(['customer.user', 'buyer', 'kitchen.user', 'kitchen.area', 'sticker'])
            ->orderBy('seq')
            ->get();

        // F171: cooks who have not sent tomorrow's dish yet (F162: by menu_until the day before) —
        // shown from when tomorrow opens, so he can call or send it for them.
        $waiting = [];
        $pairings = Pairing::open()->where('shahidar_id', $me->id)->with(['kitchen.user', 'customer.user'])->get();
        $tomorrow = now(DhakaTime::TZ)->addDay()->toDateString();
        $clock = now(DhakaTime::TZ)->format('H:i');
        foreach ($pairings->groupBy('kitchen_id') as $group) {
            $kitchen = $group->first()->kitchen;
            // F177: each cook's own window, when the admin set one.
            if ($clock >= Cutoffs::time('cook_tomorrow_from', $kitchen) && ! Cutoffs::passed('menu_until', null, $kitchen)) {
                if (! CookDay::serving($kitchen, $tomorrow)) {
                    continue;
                }
                foreach ([MealSlot::Lunch, MealSlot::Dinner] as $slot) {
                    $mine = $this->planner->expected($kitchen, $slot, $tomorrow)->where('shahidar_id', $me->id);
                    if ($mine->isEmpty() || (($m = CookMenu::for($kitchen, $tomorrow, $slot)) && ! $m->auto)) {
                        continue;
                    }
                    $waiting[] = [
                        'kitchen' => $kitchen->display_name,
                        'kitchen_id' => $kitchen->id,
                        'meal_slot' => $slot->value,
                        'kitchen_phone' => $kitchen->user->phone,
                        'kitchen_contact' => ContactHours::card($kitchen->user, [$slot], 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি। কাল '.$slot->label().'র রান্নার খবর জানতে চাই।'),
                        'customer' => $mine->first()->customer->user->name,
                        'meal_slot_label' => $slot->label(),
                        'plates' => (int) $mine->sum(fn ($p) => $p->customer->plates),
                    ];
                }
            }
        }
        $meals = MealPhase::all($orders, cash: true);

        return response()->json(['data' => [
            'date' => BookingPlanner::today(),
            'orders' => $orders->map(fn (Order $o) => $this->row($o))->values(),
            'waiting' => $waiting,
            'waiting_until' => Cutoffs::clock('menu_until'),
            // F219: weekly/monthly bills of my customers whose day is today — the only day he takes them
            'bills' => $this->billsToday($me),
            // F171: which meal is at hand; finished meals fold to one line.
            'meals' => $meals,
            'focus' => MealPhase::focus($meals),
            // F44: today's posts from my cooks, and where the plates went.
            'posts' => $this->todayPosts($me, $pairings->pluck('kitchen_id')->merge($orders->pluck('kitchen_id'))->unique()->values()),
            // F28: cash collected and not yet handed to Dawat.
            'cash_held_paisa' => $this->money->cashHeldBy($me),
            // F110: today's money — collected, paid to cooks, to Dawat — and the cooks to pay.
            'money' => app(DoorPayouts::class)->forShahidar($me),
            // F61: my customers who will not eat today's dish and want something else.
            // F188: customers' requests are Customer Experience's now.
            'meal_requests' => [],
            // F64: guest plates my customers asked for.
            'guest_meals' => GuestMealController::shahidarRows($me->id),
            // F68: office drops — their boxes are shown here, not one by one.
            'office_drops' => app(OfficeDrops::class)->forShahidar($me)->values(),
        ]]);
    }

    public function pickup(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);
        $data = $request->validate(['sticker' => ['nullable', 'string', 'max:200']]);
        FirstVisitPin::kitchen($request, $order->kitchen, $request->user()); // F206

        $order = $this->delivery->pickup($order, $request->user(), $data['sticker'] ?? null);
        CookPickupNotice::tell($order->kitchen, collect([$order]), $request->user()); // F186

        return $this->done($order, 'পিকআপ হয়েছে।');
    }

    public function deliver(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);
        $data = $request->validate([
            'code' => ['nullable', 'digits:4'],
            // F67: the box's own sticker, scanned at the door.
            'sticker' => ['nullable', 'string', 'max:200'],
            'cash_received' => ['sometimes', 'boolean'],
        ], ['code.digits' => 'কোড ৪ অঙ্কের।']);
        FirstVisitPin::customer($request, $order->customer, $request->user()); // F206

        $order = $this->delivery->deliverByShahidar($order, $request->user(), $data['code'] ?? null, $data['sticker'] ?? null);
        // F39: weekly/monthly customers pay on their bill, not at the door.
        if ($request->boolean('cash_received') && ! $order->customer?->paysByBill()) {
            $order = $this->money->markPaid($order, $request->user());
        }

        return $this->done($order, 'পৌঁছে দেওয়া হয়েছে।');
    }

    /**
     * GET /api/v1/shahidar/stickers/{code} — F67: "বক্স স্ক্যান করুন": which
     * of my boxes this is (customer, address, money), to hand it over from there.
     */
    public function scan(Request $request, string $code): JsonResponse
    {
        $normal = Sticker::normalize($code);
        $sticker = $normal ? Sticker::with('order')->where('code', $normal)->first() : null;
        if (! $sticker) {
            return response()->json(['message' => 'এই স্টিকার চেনা যাচ্ছে না। আবার স্ক্যান করুন বা নম্বরটা লিখুন।'], 422);
        }
        if ($sticker->office_drop_id) {
            return response()->json(['message' => 'এটা অফিস ড্রপের ব্যাগের স্টিকার — তালিকার "অফিস ড্রপ" থেকে বুঝিয়ে দিন।'], 422);
        }
        if (! $sticker->order) {
            return response()->json(['message' => 'এই স্টিকারটা ফাঁকা — এখনো কোনো বক্সে লাগানো হয়নি। পিকআপের সময় তালিকার "পিকআপ" থেকে লাগান।'], 422);
        }
        if ($sticker->order->shahidar_id !== $request->user()->id) {
            return response()->json(['message' => 'এই বক্স আপনার তালিকায় নেই। দাওয়াত টিমকে জানান।'], 422);
        }

        return $this->done($sticker->order, 'বক্স '.$sticker->order->code().' পাওয়া গেছে।');
    }

    /** POST /api/v1/shahidar/stickers/print — F79: named stickers for today's boxes that have none. */
    public function printStickers(Request $request, BoxLabels $labels): JsonResponse
    {
        $done = $labels->print($request->user());
        if (! $done) {
            return response()->json(['message' => 'আজকের সব বক্সের স্টিকার আগেই প্রিন্ট হয়েছে। নতুন বক্স এলে আবার চাপুন।'], 422);
        }

        return response()->json([
            'data' => ['url' => BoxLabels::url($done['batch']), 'count' => $done['count'], 'printed' => $labels->today($request->user())],
            'message' => Order::banglaDigits($done['count']).'টা বক্সের স্টিকার তৈরি — প্রিন্ট করুন।',
        ]);
    }

    /** GET /api/v1/shahidar/stickers/printed — F79: today's sheets, to print again. */
    public function printedStickers(Request $request, BoxLabels $labels): JsonResponse
    {
        return response()->json(['data' => $labels->today($request->user())]);
    }

    /** POST — cash taken later, e.g. after the customer scanned the box. */
    public function paid(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);

        return $this->done($this->money->markPaid($order, $request->user()), 'টাকা পাওয়া লিখে রাখা হলো।');
    }

    public function fail(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'কী হয়েছিল লিখুন।']);

        return $this->done($this->delivery->fail($order, $request->user(), $data['reason']), 'লিখে রাখা হয়েছে।');
    }

    /** The customer called: not today. Plates go back to the feed. */
    public function skip(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);

        return $this->done($this->planner->cancel($order, 'shahidar', $data['reason'] ?? 'গ্রাহক এলাকা ম্যানেজারকে জানিয়েছেন'), 'আজকের জন্য বাদ দেওয়া হয়েছে।');
    }

    /** The customer said yes on the phone to today's higher price (F30). */
    public function accept(Request $request, Order $order): JsonResponse
    {
        $this->mine($request, $order);

        return $this->done($this->planner->accept($order), 'গ্রাহক নেবেন, বুক হয়েছে।');
    }

    /** POST /api/v1/shahidar/kitchens/{kitchen}/posts — F43: today's food for a cook who phoned it in. */
    public function postFor(PostForCookRequest $request, Kitchen $kitchen, PostForCook $posts): JsonResponse
    {
        $me = $request->user();
        abort_unless(self::worksWith($me, $kitchen), 404);

        try {
            $post = $posts->post($kitchen, $request->validated(), $request->file('images', []), 'shahidar', $me);
        } catch (UnreadablePhotoException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['images' => [$e->getMessage()]]], 422);
        }

        return response()->json([
            'data' => ['id' => $post->id, 'title' => $post->title, 'plates_left' => $post->plates_left],
            'message' => 'পোস্ট হয়ে গেছে, গৃহিণীকে জানানো হয়েছে। '.PlateSplit::resultLine(app(PlateSplit::class)->forPost($post->load('orders'))),
        ], 201);
    }

    /** GET /api/v1/shahidar/kitchens/{kitchen}/preview — F44: where the plates will go before posting. */
    public function preview(Request $request, Kitchen $kitchen, PlateSplit $split): JsonResponse
    {
        abort_unless($request->user()->isShahidar() && self::worksWith($request->user(), $kitchen), 404);
        $data = $request->validate([
            'meal_slot' => ['required', Rule::enum(MealSlot::class)],
            'plates' => ['required', 'integer', 'min:0', 'max:20'],
            'price_taka' => ['nullable', 'integer', 'min:0', 'max:2000'],
        ]);

        return response()->json(['data' => [
            ...$split->preview(
                $kitchen, MealSlot::from($data['meal_slot']), (int) $data['plates'],
                isset($data['price_taka']) ? (int) $data['price_taka'] * 100 : null,
            ),
            // F56
            'fees' => app(CookFees::class)->forApp($kitchen),
        ]]);
    }

    public static function mealRequest(MealChoice $c): array
    {
        $user = $c->customer->user;

        return [
            'id' => $c->id,
            'meal_slot_label' => $c->meal_slot->label(),
            'customer' => $user->name,
            'phone' => $user->phone,
            'area' => $c->customer->area?->name,
            'address' => $c->customer->address,
            'kitchen' => $c->kitchen?->display_name,
            'menu_title' => $c->menu_title,
            'wish' => $c->wish,
            'handled' => $c->status === 'handled',
            'handled_note' => $c->handled_note,
            'handled_by' => $c->handler?->name,
            'contact' => ContactHours::card($user, [$c->meal_slot], 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি। আজ '.$c->meal_slot->at().' কী খেতে চান জানতে ফোন করছি।'),
        ];
    }

    /** POST /api/v1/shahidar/meal-choices/{choice}/handled {note} — F61: "ব্যবস্থা হয়েছে". */
    public function handleMealChoice(Request $request, MealChoice $choice, TodayMenu $menu): JsonResponse
    {
        abort_unless($choice->shahidar_id === $request->user()->id && $choice->choice === 'change', 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);
        $menu->handle($choice, $request->user(), $data['note'] ?? null);

        return response()->json(['message' => 'ব্যবস্থা হয়েছে বলে রাখা হলো, অ্যাডমিনকে জানানো হয়েছে।']);
    }

    /** Cooks a shahidar may post for: theirs, paired with their customers, or in their areas. */
    public static function worksWith(User $me, Kitchen $kitchen): bool
    {
        return $kitchen->shahidar_id === $me->id
            || Pairing::open()->where('kitchen_id', $kitchen->id)->where('shahidar_id', $me->id)->exists()
            || ($kitchen->area_id && $me->shahidarAreas()->whereKey($kitchen->area_id)->exists());
    }

    /**
     * F44: today's posts from the cooks this shahidar works with, and where
     * their plates went (with names: shahidars may know who).
     */
    /** F219: bills he takes today (their customer's bill day). */
    private function billsToday(User $me): array
    {
        $customerIds = Pairing::open()->where('shahidar_id', $me->id)->pluck('customer_id');

        return Bill::whereIn('customer_id', $customerIds)->whereIn('status', ['open', 'partial'])
            ->whereDate('collect_on', now(DhakaTime::TZ)->toDateString())->with('customer.user')->get()
            ->map(fn (Bill $b) => [
                'id' => $b->id,
                'number' => $b->number,
                'customer' => $b->customer?->user?->name ?: 'গ্রাহক',
                'phone' => $b->customer?->user?->phone,
                'address' => $b->customer?->address,
                'due_paisa' => $b->duePaisa(),
                'period' => BnDate::day($b->period_from).' – '.BnDate::day($b->period_to),
                'pay_label' => $b->customer?->payDayLabel(),
            ])->values()->all();
    }

    /** POST /api/v1/shahidar/bills/{bill}/collected — F219: the whole bill in cash, on its day. */
    public function billCollected(Request $request, Bill $bill, Billing $billing): JsonResponse
    {
        $billing->collectByShahidar($bill, $request->user());

        return response()->json(['message' => 'বিলের '.BnDate::taka((int) $bill->fresh()->total_paisa).' নেওয়া লেখা হলো — দাওয়াতে জমা দেবেন।']);
    }

    private function todayPosts(User $me, Collection $kitchenIds): array
    {
        $split = app(PlateSplit::class);

        return Post::whereIn('kitchen_id', $kitchenIds)
            ->where('published_at', '>=', now(DhakaTime::TZ)->startOfDay())
            ->with(['kitchen', 'orders', 'postedBy'])->latest('published_at')->get()
            ->map(function (Post $p) use ($split, $me) {
                $s = $split->forPost($p);
                $people = $split->people($p);

                return [
                    'id' => $p->id,
                    'kitchen' => $p->kitchen->display_name,
                    'kitchen_id' => $p->kitchen_id,
                    'meal_slot' => $p->meal_slot->value,
                    'meal_slot_label' => $p->meal_slot->label(),
                    'title' => $p->title,
                    'published_at' => $p->published_at?->toIso8601String(),
                    'source_label' => PublishPost::SOURCES[$p->source ?? 'cook'] ?? '',
                    'posted_by' => $p->source === 'cook' ? null : $p->postedBy?->name,
                    'split' => $s,
                    'split_line' => PlateSplit::line($s),
                    'mine' => $people->where('shahidar_id', $me->id)->count(),
                    'people' => $people->map(fn ($r) => collect($r)->except('shahidar_id')->all())->values(),
                ];
            })->values()->all();
    }

    private function mine(Request $request, Order $order): void
    {
        abort_unless($order->shahidar_id === $request->user()->id, 404);
    }

    private function done(Order $order, string $message): JsonResponse
    {
        $order->load(['customer.user', 'buyer', 'kitchen.user', 'kitchen.area', 'sticker']);

        return response()->json(['data' => $this->row($order), 'message' => $message]);
    }

    private function row(Order $o): array
    {
        // On the day of the box, its meal's delivery window is open whatever hours they chose.
        $todaySlots = $o->service_date?->isSameDay(now(DhakaTime::TZ)) ? [$o->meal_slot] : [];

        return [
            'id' => $o->id,
            'code' => $o->code(),
            'meal_slot' => $o->meal_slot->value,
            'meal_slot_label' => $o->meal_slot->label(),
            'title' => $o->title,
            'plates' => $o->plates,
            ...$o->priceTag(), // F217: with the offer, if any
            'status' => $o->status->value,
            'status_label' => $o->cancelled_by === 'cook' ? 'আজ রান্না নেই' : $o->status->label(),
            'cancel_reason' => $o->cancel_reason,
            'ask_until' => $o->ask_until?->toIso8601String(),
            // F121: in the customer's price (delivery inside), like their limit.
            'price_paisa' => intdiv($o->totalPaisa(), max(1, (int) $o->plates)), // F180: the box's own delivery; F217-ok: per plate against their limit, the box's offer is in priceTag above
            'max_price_paisa' => $o->customer?->max_price_paisa,
            // F29: one-off feed orders are marked "একবারের".
            'kind' => $o->kind,
            'confirm_method' => $o->confirm_method,
            'sticker' => $o->sticker?->displayCode(),
            'office_drop_id' => $o->office_drop_id,
            // F79: an office box's place at the office.
            'spot' => BoxLabels::spot($o),
            'kitchen' => [
                'id' => $o->kitchen_id,
                'name' => $o->kitchen->display_name,
                'phone' => $o->kitchen->user->phone,
                'address' => $o->kitchen->pickup_address ?? $o->kitchen->area?->name,
                // Owner's decision: the area manager of the box gets the way to the cook's house.
                'map_url' => OfficeRounds::mapUrl($o->kitchen->location, $o->kitchen->pickup_address ? $o->kitchen->pickup_address.', '.($o->kitchen->area?->name ?? 'ঢাকা') : null),
                // F41: may they be called now, and a free WhatsApp link.
                'contact' => ContactHours::card($o->kitchen->user, $todaySlots, 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি। বক্স '.$o->code().' নিয়ে।', $o->status === OrderStatus::Booked),
            ],
            'customer' => [
                'name' => $o->recipient()->name ?: 'ক্রেতা',
                'phone' => $o->recipient()->phone,
                'address' => $o->recipientAddress(),
                'note' => $o->recipientNote(),
                // …and to the customer's home pin (regular customers); else a search for the address.
                'map_url' => OfficeRounds::mapUrl($o->customer?->location, $o->recipientAddress()),
                // QA re-check: at the door with the box, he can always call (a 7am breakfast is outside "9am–9pm").
                'contact' => ContactHours::card($o->recipient(), $todaySlots, 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি। আপনার বক্স '.$o->code().' নিয়ে।', $o->status === OrderStatus::PickedUp),
            ],
            'paid' => $o->paid_at !== null,
            'pays_by_bill' => (bool) $o->customer?->paysByBill(),
            // F38: the cook's "ready" and where/when to collect; new boxes are highlighted.
            'ready_at' => $o->ready_at?->toIso8601String(),
            'ready_note' => $o->ready_note,
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
