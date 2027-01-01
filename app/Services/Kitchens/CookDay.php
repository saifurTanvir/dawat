<?php

namespace App\Services\Kitchens;

use App\Actions\PublishPost;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenDayOff;
use App\Models\KitchenServeDay;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\RoundStop;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Images\FoodPhotoProcessor;
use App\Services\Money\CookFees;
use App\Services\Money\CustomerPrice;
use App\Services\Money\FixedPlatePrice;
use App\Services\Money\Offers;
use App\Services\Money\PayModes;
use App\Services\Orders\BookingPlanner;
use App\Services\Orders\MealPhase;
use App\Services\Posts\FeedRoom;
use App\Services\Posts\PostForCook;
use App\Services\Push\Push;
use App\Services\Regular\CustomerDay;
use App\Services\Regular\NoAnswer;
use App\Services\Regular\OfficeRounds;
use App\Services\Settings\Cutoffs;
use App\Support\BnDate;
use App\Support\ContactHours;
use App\Support\DhakaTime;
use App\Support\Roles;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The simple cook journey (owner, 3 Dec), page 1 "আজকের কাজ":
 *
 * - "কাল খাবার দেবেন?" — she can change it from 3pm to midnight the day before;
 *   a day she did not answer carries her last answer (first time: yes). Just
 *   after midnight a day she said no is applied: her regular customers are told
 *   and the area manager finds someone else (BookingPlanner::cookOff).
 * - F162 (owner, 7 Dec): the day before, by 9pm (menu_until), for each meal with regular
 *   customers tomorrow she writes what she will cook, at what price (a CookMenu). A reminder
 *   goes at 8:30pm; at 9pm a meal still without one gets "আজকের ঘরের খাবার" at her last
 *   price, and her customers are told tomorrow's dish and price (they can say no until 10pm).
 *   At 7am (menu_publish) each menu is posted and the boxes are booked; plates for the feed
 *   wait until she taps "খাবার তৈরি".
 * - "খাবার তৈরি" (lunch 10am–2pm, dinner 5pm–9pm) tells the area manager, and
 *   marks her ready on today's office round.
 *
 * Owner, 3 Dec: she types her own price per plate each time (her last price is
 * filled in) and sees what she gets after Dawat's share; she may add 1–2 photos.
 * The 10am post uses her last price.
 */
class CookDay
{
    /** Meals on this page for now. */
    public const SLOTS = [MealSlot::Lunch, MealSlot::Dinner];

    // The times (when "কাল খাবার দেবেন?" can change, menu by, "খাবার তৈরি") are the admin's: Cutoffs.

    public const AUTO_TITLE = 'আজকের ঘরের খাবার';

    public function __construct(private readonly BookingPlanner $planner) {}

    public static function now(): Carbon
    {
        return now(DhakaTime::TZ);
    }

    /** Is she cooking on this day? Her answer for the day, else her last answer before it, else yes. */
    public static function serving(Kitchen $kitchen, string $date): bool
    {
        $row = KitchenServeDay::where('kitchen_id', $kitchen->id)->whereDate('date', '<=', $date)->orderByDesc('date')->first();

        return $row?->serving ?? true;
    }

    /** From the admin's time (3pm) until the admin's end (midnight): tomorrow's answer can be changed. */
    public static function toggleOpen(?CarbonInterface $at = null, ?Kitchen $kitchen = null): bool
    {
        $clock = ($at ?? self::now())->format('H:i');

        return $clock >= Cutoffs::time('cook_tomorrow_from', $kitchen) && $clock < Cutoffs::time('cook_tomorrow_until', $kitchen);
    }

    public function setTomorrow(Kitchen $kitchen, bool $serving, ?User $by): void
    {
        if (! self::toggleOpen(null, $kitchen)) {
            throw ValidationException::withMessages(['serving' => 'কালকের খাবারের কথা আজ '.Cutoffs::clock('cook_tomorrow_from', $kitchen).' থেকে '.Cutoffs::clockOf('cook_tomorrow_until', $kitchen).' মধ্যে বদলানো যায়।']);
        }
        $tomorrow = self::now()->addDay()->toDateString();
        $was = self::serving($kitchen, $tomorrow);
        KitchenServeDay::updateOrCreate(
            ['kitchen_id' => $kitchen->id, 'date' => $tomorrow],
            ['serving' => $serving, 'set_by' => $by?->id],
        );
        if ($was && ! $serving) {
            self::tellCxTomorrowOff($kitchen, $tomorrow);
        }
    }

    /** F188: a cook not cooking tomorrow — Customer Experience arranges her customers. */
    public static function tellCxTomorrowOff(Kitchen $kitchen, string $tomorrow): void
    {
        $customers = Pairing::open()->where('kitchen_id', $kitchen->id)->with('customer.user')->get()
            ->filter(fn (Pairing $p) => $p->customer && $p->customer->takesOn($tomorrow));
        if ($customers->isEmpty()) {
            return;
        }
        CxIssues::raise('cook_off', "{$kitchen->display_name} কাল খাবার দেবেন না",
            Order::banglaDigits((string) $customers->count()).' জন গ্রাহক: '.$customers->map(fn ($p) => $p->customer->user?->name ?: $p->customer->user?->phone)->implode(', '),
            ['kitchen_id' => $kitchen->id, 'service_date' => $tomorrow]);
    }

    /** Everything page 1 shows. */
    public function page(Kitchen $kitchen): array
    {
        $now = self::now();
        $today = $now->toDateString();
        $tomorrow = $now->copy()->addDay()->toDateString();
        $servingToday = self::serving($kitchen, $today);
        $servingTomorrow = self::serving($kitchen, $tomorrow);
        $hasCustomers = Pairing::open()->where('kitchen_id', $kitchen->id)->exists();
        // F171: a meal folds once the area manager has taken every box of it.
        $meals = MealPhase::all(Order::where('kitchen_id', $kitchen->id)->whereDate('service_date', $today)->whereNotNull('shahidar_id')->get(), handedOver: true);

        return [
            'meals' => $meals,
            'focus' => MealPhase::focus($meals),
            'has_customers' => $hasCustomers,
            'today' => [
                'date' => $today,
                'label' => 'আজ '.self::dayName($today),
                'serving' => $servingToday,
                'slots' => $servingToday ? $this->slots($kitchen, $now) : [],
            ],
            'tomorrow' => [
                'date' => $tomorrow,
                'label' => 'কাল '.self::dayName($tomorrow),
                'serving' => $servingTomorrow,
                'editable' => self::toggleOpen($now, $kitchen),
                'opens' => Cutoffs::clock('cook_tomorrow_from', $kitchen),
                'closes' => Cutoffs::clock('cook_tomorrow_until', $kitchen),
                'customers' => collect(self::SLOTS)->mapWithKeys(fn (MealSlot $s) => [$s->value => [
                    'label' => $s->label(),
                    'people' => $this->planner->expected($kitchen, $s, $tomorrow)->count(),
                ]])->all(),
                // F162: tomorrow's dish and price for each meal she has regulars for.
                'slots' => $servingTomorrow ? $this->tomorrowSlots($kitchen, $tomorrow) : [],
            ],
            'offers' => Offers::cookBanners($kitchen), // F217: "🎁 ১৮ ডিসে – ২৪ ডিসে: দাওয়াতের ফি মাফ"
            'menu_until' => Cutoffs::clock('menu_until', $kitchen),
            'menu_reminder' => Cutoffs::clock('menu_reminder', $kitchen),
            'menu_publish' => Cutoffs::at('menu_publish', $kitchen),
            'public' => $servingToday ? $this->publicSlots($kitchen, $now) : [],
            // What comes off her price, so the page can show "আপনি পাবেন" while she types.
            // F215: with her box share, so "আপনি পাবেন" on the menu form takes it off too.
            'fees' => collect(app(CookFees::class)->forApp($kitchen))->map(fn ($r) => is_array($r) ? ['type' => $r['type'], 'value' => $r['value']] : $r)->all(), // F262: 'flat' is her pay per plate or null
        ];
    }

    /** Today's meals with regular customers. */
    private function slots(Kitchen $kitchen, Carbon $now): array
    {
        $clock = $now->format('H:i');

        return collect(self::SLOTS)->map(function (MealSlot $slot) use ($kitchen, $clock) {
            $waiting = $this->planner->expected($kitchen, $slot);
            $boxes = $this->todayOrders($kitchen, $slot)->where('status', '!=', OrderStatus::Cancelled);
            if ($waiting->isEmpty() && $boxes->isEmpty()) {
                return null;
            }
            $post = self::todayPost($kitchen, $slot);
            // F162: before the morning post, last night's menu is what she is cooking.
            $menu = $post ? null : CookMenu::for($kitchen, BookingPlanner::today(), $slot);
            [$from, $to] = Cutoffs::ready($slot->value, $kitchen);
            $collect = $boxes->filter(fn (Order $o) => in_array($o->status, [OrderStatus::Booked, OrderStatus::Asking], true) && ! $o->isSelfPickup() && $o->shahidar_id);
            $readyAt = $boxes->whereNotNull('ready_at')->max('ready_at');

            return [
                'meal_slot' => $slot->value,
                'label' => $slot->label(),
                'people' => $waiting->count() + $boxes->whereNotNull('customer_id')->unique('customer_id')->count(),
                'plates' => (int) $waiting->sum(fn (Pairing $p) => $p->customer->plates) + (int) $boxes->sum('plates'),
                'menu' => ($title = $post?->title ?? $menu?->title) && $title !== self::AUTO_TITLE ? $title : null,
                'auto_posted' => ($post?->title ?? $menu?->title) === self::AUTO_TITLE,
                // F162: today's dish was settled last night and posted in the morning.
                'can_send' => false,
                'posted' => $post !== null,
                'closed_note' => $post || $menu ? null : 'গত রাতে রান্নার কথা আসেনি — '.Cutoffs::at('menu_publish', $kitchen).' আগের দামে “'.self::AUTO_TITLE.'” যাবে।',
                // "গ্রাহকের পছন্দ-অপছন্দ": what today's customers don't eat or like, without names.
                'tastes' => CustomerDay::tastes($waiting->map(fn (Pairing $p) => $p->customer)
                    ->merge(Customer::whereIn('id', $boxes->pluck('customer_id')->filter())->get())->unique('id')),
                'price_taka' => ($p = $post?->price_paisa ?? $menu?->price_paisa ?? self::price($kitchen, $slot)) ? intdiv($p, 100) : null,
                'fixed_price' => FixedPlatePrice::applies($kitchen), // owner, 30 Dec: no price box for her
                // Owner, 3 Dec: plates left over her regulars can go to the feed on the same post.
                'free' => ($room = FeedRoom::for($kitchen, $slot))['free'],
                'extra' => $post ? max(0, (int) $post->plates_total - $room['regular']) : 0,
                'feed_note' => FeedRoom::why($room, $slot),
                'images' => $post ? $post->images->map(fn ($img) => $img->url())->values()->all() : [],
                'ready_from' => ContactHours::clock($from),
                'ready_to' => ContactHours::clock($to),
                'ready_open' => $clock >= $from && $clock < $to,
                'can_ready' => $collect->isNotEmpty() && $readyAt === null,
                'ready_at' => $readyAt ? Carbon::parse($readyAt)->toIso8601String() : null,
                // F217: an offer letting off Dawat's fee on this meal ("দাওয়াতের ফি মাফ")
                'cook_offer' => ($offBox = $boxes->first(fn (Order $o) => $o->cook_offer_paisa > 0))
                    ? (Offers::cookText(Offer::find($offBox->cook_offer_id ?? $offBox->offer_id)) ?? 'দাওয়াতের ফিতে ছাড়')
                    : Offers::cookTextOn($kitchen, BookingPlanner::today()),
                'cook_offer_paisa' => (int) $boxes->sum('cook_offer_paisa'),
            ];
        })->filter()->values()->all();
    }

    /**
     * F162: "কাল কী রান্না করবেন" — tomorrow's dish, price, photos and plates for the feed,
     * sent the day before until menu_until; sending again changes it. Posted next morning.
     *
     * @param  list<UploadedFile>  $images  0–2 photos; none keeps what is there
     */
    public function sendMenu(Kitchen $kitchen, MealSlot $slot, string $text, int $pricePaisa, array $images, ?User $by, int $extra = 0): CookMenu
    {
        $pricePaisa = (int) FixedPlatePrice::for($kitchen, $pricePaisa); // owner, 30 Dec
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        $tomorrow = self::now()->addDay()->toDateString();
        if (Cutoffs::passed('menu_until', self::now(), $kitchen)) {
            throw ValidationException::withMessages(['text' => 'কালকের রান্নার কথা আজ '.Cutoffs::clockOf('menu_until', $kitchen).' মধ্যে পাঠাতে হয়। এখন আর বদলানো যাবে না।']);
        }
        if (! self::serving($kitchen, $tomorrow)) {
            throw ValidationException::withMessages(['text' => 'কাল আপনি খাবার দিচ্ছেন না।']);
        }
        if ($pricePaisa < 100) {
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }
        if ($extra > 0) {
            FeedRoom::check($kitchen, $slot, $extra, 'extra_plates');
        }
        if ($this->planner->expected($kitchen, $slot, $tomorrow)->isEmpty()) {
            throw ValidationException::withMessages(['text' => 'কাল '.$slot->of().' আপনার কোনো গ্রাহক নেই।']);
        }

        $menu = CookMenu::for($kitchen, $tomorrow, $slot) ?? new CookMenu(['kitchen_id' => $kitchen->id, 'date' => $tomorrow, 'meal_slot' => $slot]);
        $photos = $menu->images ?? [];
        if ($images) {
            $photos = [];
            foreach (array_values($images) as $i => $file) {
                $photos[] = [...app(FoodPhotoProcessor::class)->store($file, 'menus/'.$kitchen->id), 'sort_order' => $i];
            }
        }
        $menu->fill(['title' => $text, 'price_paisa' => $pricePaisa, 'extra_plates' => $extra, 'images' => $photos ?: null, 'auto' => false, 'sent_by' => $by?->id])->save();

        return $menu;
    }

    /** Tomorrow's meals with regular customers: her dish and price so far, until menu_until. */
    private function tomorrowSlots(Kitchen $kitchen, string $tomorrow): array
    {
        $open = ! Cutoffs::passed('menu_until', self::now(), $kitchen);

        return collect(self::SLOTS)->map(function (MealSlot $slot) use ($kitchen, $tomorrow, $open) {
            $waiting = $this->planner->expected($kitchen, $slot, $tomorrow);
            if ($waiting->isEmpty()) {
                return null;
            }
            $menu = CookMenu::for($kitchen, $tomorrow, $slot);
            $room = FeedRoom::for($kitchen, $slot);

            return [
                'meal_slot' => $slot->value,
                'label' => $slot->label(),
                'people' => $waiting->count(),
                'plates' => (int) $waiting->sum(fn (Pairing $p) => $p->customer->plates),
                'menu' => $menu && ! $menu->auto ? $menu->title : null,
                'auto_posted' => (bool) $menu?->auto,
                'can_send' => $open,
                'tastes' => CustomerDay::tastes($waiting->map(fn (Pairing $p) => $p->customer)),
                'price_taka' => ($p = $menu?->price_paisa ?? self::price($kitchen, $slot)) ? intdiv($p, 100) : null,
                'fixed_price' => FixedPlatePrice::applies($kitchen), // owner, 30 Dec: no price box for her
                'free' => $room['free'],
                'extra' => (int) ($menu?->extra_plates ?? 0),
                'feed_note' => FeedRoom::why($room, $slot),
                'images' => collect($menu?->images ?? [])->map(fn (array $img) => Storage::disk(config('filesystems.media_disk'))->url($img['path']))->values()->all(),
                'cook_offer' => Offers::cookTextOn($kitchen, $tomorrow), // F217
            ];
        })->filter()->values()->all();
    }

    /**
     * Owner, 3 Dec: meals she has no regular customer for — she may post them on the
     * feed ("আজকের দাওয়াত") for people nearby, up to her plates per meal.
     */
    private function publicSlots(Kitchen $kitchen, Carbon $now): array
    {
        $clock = $now->format('H:i');

        return collect(self::SLOTS)->map(function (MealSlot $slot) use ($kitchen, $clock) {
            $room = FeedRoom::for($kitchen, $slot);
            $post = self::todayPost($kitchen, $slot);
            $until = Cutoffs::ready($slot->value, $kitchen)[1];

            return [
                'meal_slot' => $slot->value,
                'label' => $slot->label(),
                'regular' => $room['regular'] > 0,
                'cap' => $room['cap'],
                'free' => $room['free'],
                'why' => FeedRoom::why($room, $slot),
                'post' => $post && $room['regular'] === 0 ? [
                    'title' => $post->title,
                    'price_taka' => intdiv((int) $post->price_paisa, 100),
                    'plates_total' => (int) $post->plates_total,
                    'plates_left' => (int) $post->plates_left,
                    // F162: not on the feed until she taps "খাবার তৈরি".
                    'held' => (bool) $post->hold_until_ready,
                ] : null,
                'ready_from' => ContactHours::clock(Cutoffs::ready($slot->value, $kitchen)[0]),
                'ready_to' => ContactHours::clock($until),
                'ready_open' => $clock >= Cutoffs::ready($slot->value, $kitchen)[0] && $clock < $until,
                'can_post' => $room['regular'] === 0 && $room['free'] > 0 && ! $post && $clock < $until,
                'until' => ContactHours::clock($until),
                'price_taka' => ($p = self::price($kitchen, $slot)) ? intdiv($p, 100) : null,
                'fixed_price' => FixedPlatePrice::applies($kitchen), // owner, 30 Dec: no price box for her
                'images' => [],
                'menu' => null,
                'can_send' => true,
                'tastes' => [],
            ];
        })->values()->all();
    }

    /** A post for the feed, for a meal she has no regular customer for. */
    public function sendPublic(Kitchen $kitchen, MealSlot $slot, string $text, int $pricePaisa, int $plates, array $images, ?User $by): Post
    {
        $pricePaisa = (int) FixedPlatePrice::for($kitchen, $pricePaisa); // owner, 30 Dec
        $room = FeedRoom::for($kitchen, $slot);
        if ($room['regular'] > 0) {
            throw ValidationException::withMessages(['plates' => $room['free'] > 0
                ? 'এই বেলায় আপনার নিয়মিত গ্রাহক আছেন — বাড়তি প্লেট ওপরের "কী রান্না করবেন" ফর্মে "সবার জন্য বাড়তি প্লেট" ঘরে দিন।'
                : FeedRoom::why($room, $slot)]);
        }
        if (! self::serving($kitchen, BookingPlanner::today())) {
            throw ValidationException::withMessages(['text' => 'আজ আপনি খাবার দিচ্ছেন না।']);
        }
        if (self::now()->format('H:i') >= Cutoffs::ready($slot->value, $kitchen)[1]) {
            throw ValidationException::withMessages(['text' => 'আজ '.$slot->of().' পোস্ট দেওয়ার সময় পেরিয়ে গেছে।']);
        }
        if ($pricePaisa < 100) {
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }
        FeedRoom::check($kitchen, $slot, $plates, 'plates');
        if ($kitchen->status !== KitchenStatus::Approved || ! $kitchen->isSetUp()) {
            throw ValidationException::withMessages(['text' => 'আপনার রান্নাঘর এখনো পুরো চালু হয়নি। দাওয়াত টিম ঠিক করে দেবে।']);
        }

        $post = app(PublishPost::class)->handle($kitchen, [
            'title' => trim(preg_replace('/\s+/u', ' ', $text)),
            'price_taka' => intdiv($pricePaisa, 100),
            'plates_total' => $plates,
            'meal_slot' => $slot->value,
            'available_hours' => self::hoursUntilReadyEnds($slot, $kitchen),
            'reuse_photos' => false,
        ], $images, $by && $by->id !== $kitchen->user_id ? 'shahidar' : 'cook', $by);
        // F162 (owner, 7 Dec): people nearby see it when she taps "খাবার তৈরি".
        $post->holdForReady();

        return $post;
    }

    /** Hours from now until this meal's "খাবার তৈরি" window closes (at least 3), for a post's life. */
    public static function hoursUntilReadyEnds(MealSlot $slot, ?Kitchen $kitchen = null): int
    {
        $to = Cutoffs::ready($slot->value, $kitchen)[1] ?? '21:00';
        $end = self::now()->setTimeFromTimeString($to === '24:00' ? '23:59' : $to);

        return max(3, (int) ceil(self::now()->diffInMinutes($end, false) / 60) + 1);
    }

    /** "খাবার তৈরি": tells the area manager and marks her ready on today's office round. */
    public function ready(Kitchen $kitchen, MealSlot $slot): int
    {
        [$from, $to] = Cutoffs::ready($slot->value, $kitchen);
        $clock = self::now()->format('H:i');
        if (! $from || $clock < $from || $clock >= $to) {
            throw ValidationException::withMessages(['meal_slot' => $slot->label().'র "খাবার তৈরি" জানানো যায় '.ContactHours::clock($from).' থেকে '.Cutoffs::of(ContactHours::clock($to)).' মধ্যে।']);
        }
        // F162: the plates for people nearby go on the feed now.
        $released = 0;
        if ($post = self::todayPost($kitchen, $slot)) {
            $released = $post->releaseHeld();
        }
        $hasBoxes = Order::where('kitchen_id', $kitchen->id)->whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value)
            ->where('status', OrderStatus::Booked)->whereNotNull('shahidar_id')->where(fn ($q) => $q->whereNull('receive')->orWhere('receive', '!=', 'self'))->exists();
        if (! $hasBoxes && $released === 0 && ! $post?->wasChanged('hold_until_ready')) {
            throw ValidationException::withMessages(['meal_slot' => 'এই বেলায় জানানোর মতো কিছু নেই।']);
        }
        $n = $hasBoxes ? app(CookActions::class)->ready($kitchen, $slot, null) : 0;

        RoundStop::where('kitchen_id', $kitchen->id)->where('kind', OfficeRounds::PICKUP)->whereNull('picked_at')
            ->whereHas('drop', fn ($d) => $d->whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value))
            ->get()->each(fn (RoundStop $s) => app(OfficeRounds::class)->reply($s, 'ready'));

        return $n;
    }

    /**
     * Just after midnight: a cook who said "no" for today — her regular customers
     * are told and the area manager finds someone else.
     *
     * @return int customers told
     */
    public function applyDaysOff(): int
    {
        $today = BookingPlanner::today();
        $told = 0;
        // F266: a meal she sent no menu for (rule "মেনু না দিলে খাবার যাবে না"): her customers' boxes are off.
        KitchenDayOff::whereDate('date', $today)->where('reason', 'no_menu')->with('kitchen')->get()
            ->each(function (KitchenDayOff $off) use (&$told) {
                if ($off->kitchen && self::serving($off->kitchen, BookingPlanner::today())) {
                    $told += $this->planner->cookOff($off->kitchen, MealSlot::from($off->meal_slot))->count();
                }
            });
        Kitchen::whereIn('id', Pairing::open()->select('kitchen_id'))->get()
            ->reject(fn (Kitchen $k) => self::serving($k, $today))
            ->each(function (Kitchen $k) use (&$told) {
                foreach (MealSlot::cases() as $slot) {
                    $told += $this->planner->cookOff($k, $slot)->count();
                }
            });

        return $told;
    }

    /** F162: at the admin's reminder time (8:30pm): "কাল কী রান্না করবেন?" to cooks who have not sent it. */
    public function remind(): int
    {
        $tomorrow = self::now()->addDay()->toDateString();
        $n = 0;
        foreach ($this->servingOn($tomorrow)->filter(fn (Kitchen $k) => Cutoffs::isNow('menu_reminder', self::now(), $k)) as $k) {
            $slots = collect(self::SLOTS)->filter(fn (MealSlot $s) => ! CookMenu::for($k, $tomorrow, $s) && $this->planner->expected($k, $s, $tomorrow)->isNotEmpty());
            if ($slots->isEmpty()) {
                continue;
            }
            $what = $slots->map(fn (MealSlot $s) => $s->label())->implode(' আর ');
            Push::toUser($k->user_id, "কাল {$what}ে কী রান্না করবেন?", Cutoffs::clockOf('menu_until', $k).' মধ্যে অ্যাপে খাবার আর দাম লিখে পাঠান। না পাঠালে আগের দামে "'.self::AUTO_TITLE.'" চলে যাবে।', '/cook', 'cook-menu-'.$tomorrow);
            $n++;
        }

        return $n;
    }

    /**
     * F162: at menu_until (9pm): a meal still without tomorrow's menu gets "আজকের ঘরের খাবার"
     * at her last price; then every regular customer is told tomorrow's dish and price.
     */
    public function closeMenus(): int
    {
        $tomorrow = self::now()->addDay()->toDateString();
        $n = 0;
        // F177: each cook at her own time (the admin may have set one for her).
        $closing = $this->servingOn($tomorrow)->filter(fn (Kitchen $k) => Cutoffs::isNow('menu_until', self::now(), $k));
        foreach ($closing as $k) {
            foreach (self::SLOTS as $slot) {
                if (CookMenu::for($k, $tomorrow, $slot) || $this->planner->expected($k, $slot, $tomorrow)->isEmpty()) {
                    continue;
                }
                // F266: no menu → no food that meal (default), or her last menu again
                if (app(NoAnswer::class)->closeCook($k, $slot, $tomorrow, $this->planner) !== null) {
                    $n++;

                    continue;
                }
                $price = self::price($k, $slot);
                if (! $price) {
                    $this->tellAdminsNoPrice($k);

                    continue;
                }
                CookMenu::create(['kitchen_id' => $k->id, 'date' => $tomorrow, 'meal_slot' => $slot, 'title' => self::AUTO_TITLE, 'price_paisa' => $price, 'auto' => true]);
                Push::toUser($k->user_id, 'কাল '.$slot->of().' রান্নার কথা আসেনি',
                    Cutoffs::clockOf('menu_until', $k).' মধ্যে না আসায় "'.self::AUTO_TITLE.'" নামে আপনার আগের দামে গ্রাহককে জানানো হচ্ছে। খাবার যথারীতি যাবে।', '/cook', 'cook-auto-'.$k->id.'-'.$tomorrow);
                $n++;
            }
        }
        // Not after 10:30pm (the first night of F162 closed at midnight): no pushes in the night, and
        // with nobody told, the morning asks again about a price over someone's limit (F30).
        if (self::now()->format('H:i') < '22:30') {
            CookMenu::whereDate('date', $tomorrow)->whereNull('customers_told_at')->whereIn('kitchen_id', $closing->pluck('id'))->get()
                ->each(fn (CookMenu $m) => $this->tellMenu($m));
        }

        return $n;
    }

    /** F162: each regular customer hears tomorrow's dish and price (and if it is over their limit). */
    public function tellCustomers(string $date): int
    {
        $told = 0;
        CookMenu::whereDate('date', $date)->whereNull('customers_told_at')->with('kitchen')->get()->each(function (CookMenu $menu) use (&$told) {
            $told += $this->tellMenu($menu);
        });

        return $told;
    }

    /** One menu: each of its regular customers hears the dish and price. */
    public function tellMenu(CookMenu $menu): int
    {
        $told = 0;
        $date = $menu->date instanceof CarbonInterface ? $menu->date->toDateString() : (string) $menu->date;
        $menu->loadMissing('kitchen');
        foreach ($this->planner->expected($menu->kitchen, $menu->meal_slot, $date) as $p) {
            $c = $p->customer;
            $quote = CustomerPrice::forCustomer($menu->price_paisa, $c, $date, $menu->meal_slot);
            $price = $quote['paisa'];
            // Owner (1 Jan): a customer who pays Dawat a flat price is never held up by a price limit.
            $limit = PayModes::flatFor($c) === null ? $c->max_price_paisa : null;
            $over = $limit !== null && $price > $limit;
            Push::toUser($c->user_id,
                'কাল '.$menu->meal_slot->of().': '.$menu->title.' · '.($quote['estimate'] ? 'আনুমানিক ' : '').'৳'.Order::banglaDigits((string) intdiv($price, 100)),
                ($over ? 'দাম আপনার ঠিক করা সর্বোচ্চ ৳'.Order::banglaDigits((string) intdiv($limit, 100)).'-এর বেশি। ' : '')
                .(NoAnswer::mustConfirm($c, $date) && ! NoAnswer::confirmed($c, $date, $menu->meal_slot) // F266
                    ? NoAnswer::customerLine($c)
                    : 'খেতে না চাইলে আজ '.Cutoffs::clockOf('customer_tomorrow_until', $c).' মধ্যে অ্যাপে "খাব না" দিন — না বললে খাবার আসবে।'),
                '/regular', 'menu-'.$c->id.'-'.$date.'-'.$menu->meal_slot->value);
            if ($over) { // F225: call before the meal is lost to its price
                CxIssues::price($c, $date, $menu->meal_slot, 'দাম সীমার বেশি: '.($c->user?->name ?: 'গ্রাহক').'-এর কাল '.$menu->meal_slot->of(),
                    'কালকের প্লেট ৳'.Order::banglaDigits((string) intdiv($price, 100)).', সীমা ৳'.Order::banglaDigits((string) intdiv($limit, 100))
                    .'। গ্রাহককে জানানো হয়েছে; "খাব না" দিলে খাবার যাবে না। আজ রাতেই ফোন করুন — রাজি করান, অফার দিন বা অন্য গৃহিণী।', null, $menu->kitchen_id);
            }
            $told++;
        }
        $menu->forceFill(['customers_told_at' => now()])->save();

        return $told;
    }

    /**
     * F162: at menu_publish (7am): last night's menus are posted and the boxes booked; plates
     * for the feed wait for "খাবার তৈরি". A meal with customers but no menu (a cook who joined
     * late, a day the rules changed) is posted as "আজকের ঘরের খাবার" at her last price.
     */
    public function publishMenus(): int
    {
        $today = BookingPlanner::today();
        $n = 0;
        foreach ($this->servingOn($today)->filter(fn (Kitchen $k) => Cutoffs::isNow('menu_publish', self::now(), $k)) as $k) {
            foreach (self::SLOTS as $slot) {
                $plates = (int) $this->planner->expected($k, $slot)->sum(fn (Pairing $p) => $p->customer->plates);
                $menu = CookMenu::for($k, $today, $slot);
                if ($plates < 1 || self::todayPost($k, $slot) || PostForCook::offToday($k->id, $slot)) {
                    continue;
                }
                try {
                    $fallback = $menu === null;
                    $menu ??= new CookMenu(['kitchen_id' => $k->id, 'date' => $today, 'meal_slot' => $slot, 'title' => self::AUTO_TITLE, 'price_paisa' => (int) self::price($k, $slot), 'auto' => true]);
                    $post = $this->publishMenu($menu, $k);
                    if ($fallback) {
                        Push::toUser($k->user_id, 'আজ '.$slot->of().' রান্নার কথা আসেনি',
                            'গত রাতে না আসায় "'.self::AUTO_TITLE.'" নামে আপনার আগের দামে গ্রাহককে জানানো হয়েছে। খাবার যথারীতি যাবে।', '/cook', 'cook-auto-'.$post->id);
                    }
                    $n++;
                } catch (ValidationException $e) {
                    report($e);
                }
            }
        }

        return $n;
    }

    /** Her last price for this meal, else her last price at all: what the price box starts with, and the 10am post's price. */
    public static function price(Kitchen $kitchen, MealSlot $slot): ?int
    {
        if (FixedPlatePrice::applies($kitchen)) {
            return FixedPlatePrice::paisa(); // owner, 30 Dec: Dawat's plate price
        }

        return Post::where('kitchen_id', $kitchen->id)->where('meal_slot', $slot->value)->latest('id')->value('price_paisa')
            ?: Post::where('kitchen_id', $kitchen->id)->latest('id')->value('price_paisa');
    }

    /** What comes off one plate at this price, and what she gets. */
    public static function share(Kitchen $kitchen, int $pricePaisa): array
    {
        $b = app(CookFees::class)->breakdown($kitchen, $pricePaisa);

        return ['fee_paisa' => $b['platform'] + $b['delivery'], 'box_paisa' => $b['box'], 'cook_paisa' => $b['cook']]; // F215
    }

    public static function todayPost(Kitchen $kitchen, MealSlot $slot): ?Post
    {
        return Post::where('kitchen_id', $kitchen->id)->where('meal_slot', $slot->value)
            ->where('status', '!=', PostStatus::Hidden)
            ->where('published_at', '>=', DhakaTime::startOfDay())->latest('id')->first();
    }

    public static function dayName(string $date): string
    {
        $d = Carbon::parse($date, DhakaTime::TZ);

        return ['রবিবার', 'সোমবার', 'মঙ্গলবার', 'বুধবার', 'বৃহস্পতিবার', 'শুক্রবার', 'শনিবার'][$d->dayOfWeek].', '.BnDate::day($d);
    }

    /** F162: one meal's menu becomes today's post; her regulars' boxes are booked, the feed's plates held. */
    /** @param  int  $more  plates for boxes booked by hand after it goes up (F176) */
    public function publishMenu(CookMenu $menu, ?Kitchen $kitchen = null, int $more = 0): Post
    {
        $kitchen ??= $menu->kitchen;
        $plates = (int) $this->planner->expected($kitchen, $menu->meal_slot)->sum(fn (Pairing $p) => $p->customer->plates) + $more;
        if ($plates < 1) {
            throw ValidationException::withMessages(['text' => 'আজ '.$menu->meal_slot->of().' কোনো গ্রাহক নেই।']);
        }
        try {
            BookingPlanner::$priceSeenNightBefore = $menu->customers_told_at !== null;
            $post = $this->post($kitchen, $menu->meal_slot, $menu->title, $menu->price_paisa ?: null, $plates + (int) $menu->extra_plates, [],
                $menu->sent_by ? User::find($menu->sent_by) : null, $menu);
        } finally {
            BookingPlanner::$priceSeenNightBefore = false;
        }
        if ($menu->exists) {
            $menu->forceFill(['post_id' => $post->id])->save();
        }

        return $post;
    }

    /** She has never sent a price, so her meal can't be set for her: the admins call her. */
    private function tellAdminsNoPrice(Kitchen $kitchen): void
    {
        User::role(Roles::ADMIN)->pluck('id')->each(fn ($id) => Push::toUser($id, "{$kitchen->display_name}-এর খাবার ঠিক হয়নি",
            'উনি কখনো দাম দিয়ে খাবার পাঠাননি, তাই আগের দামে নিজে থেকে ঠিক করা গেল না। ওনার সাথে কথা বলুন।', '/admin/kitchens/'.$kitchen->id.'/edit', 'kitchen-price-'.$kitchen->id));
    }

    private function post(Kitchen $kitchen, MealSlot $slot, string $title, ?int $price, int $plates, array $images, ?User $by, ?CookMenu $menu = null): Post
    {
        if (! $price) {
            $this->tellAdminsNoPrice($kitchen);
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }

        if ($kitchen->status !== KitchenStatus::Approved || ! $kitchen->isSetUp()) {
            throw ValidationException::withMessages(['text' => 'আপনার রান্নাঘর এখনো পুরো চালু হয়নি। দাওয়াত টিম ঠিক করে দেবে।']);
        }
        $post = app(PublishPost::class)->handle($kitchen, [
            'title' => $title,
            'price_taka' => intdiv($price, 100),
            'plates_total' => $plates,
            'meal_slot' => $slot->value,
            'available_hours' => self::hoursUntilReadyEnds($slot, $kitchen),
            // Today's dish is new: yesterday's photo would show the wrong food.
            'reuse_photos' => false,
        ], $images, $by ? ($by->id === $kitchen->user_id ? 'cook' : 'shahidar') : 'auto', $by);
        // F162: the photos she sent last night.
        foreach ($menu?->images ?? [] as $i => $img) {
            $post->images()->create(['path' => $img['path'], 'width' => $img['width'] ?? null, 'height' => $img['height'] ?? null, 'sort_order' => $img['sort_order'] ?? $i]);
        }
        // F162: plates beyond her regulars go to the feed when she taps "খাবার তৈরি".
        $post->refresh()->holdForReady();

        return $post;
    }

    /** @return Collection<int, Order> */
    private function todayOrders(Kitchen $kitchen, MealSlot $slot): Collection
    {
        return Order::where('kitchen_id', $kitchen->id)->whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value)->get();
    }

    /** @return Collection<int, Kitchen> */
    private function servingOn(string $date): Collection
    {
        return Kitchen::whereIn('id', Pairing::open()->select('kitchen_id'))->with('user')->get()
            ->filter(fn (Kitchen $k) => self::serving($k, $date));
    }
}
