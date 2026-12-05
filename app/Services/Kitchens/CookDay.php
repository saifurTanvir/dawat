<?php

namespace App\Services\Kitchens;

use App\Actions\PublishPost;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenServeDay;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\Post;
use App\Models\RoundStop;
use App\Models\User;
use App\Services\Images\FoodPhotoProcessor;
use App\Services\Money\CookFees;
use App\Services\Orders\BookingPlanner;
use App\Services\Posts\FeedRoom;
use App\Services\Posts\PostForCook;
use App\Services\Push\Push;
use App\Services\Regular\CustomerDay;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The simple cook journey (owner, 3 Dec), page 1 "আজকের কাজ":
 *
 * - "কাল খাবার দেবেন?" — she can change it from 3pm to midnight the day before;
 *   a day she did not answer carries her last answer (first time: yes). Just
 *   after midnight a day she said no is applied: her regular customers are told
 *   and the area manager finds someone else (BookingPlanner::cookOff).
 * - For each meal with regular customers that day (lunch and dinner for now) she
 *   writes what she is cooking, at what price, and sends it by 10am. Sending posts it for her
 *   (customers see it like any post and their boxes are booked). If she has not
 *   sent it by 10am, it is posted as "আজকের ঘরের খাবার" so the food still goes.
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
    public static function toggleOpen(?CarbonInterface $at = null): bool
    {
        $clock = ($at ?? self::now())->format('H:i');

        return $clock >= Cutoffs::time('cook_tomorrow_from') && $clock < Cutoffs::time('cook_tomorrow_until');
    }

    public function setTomorrow(Kitchen $kitchen, bool $serving, ?User $by): void
    {
        if (! self::toggleOpen()) {
            throw ValidationException::withMessages(['serving' => 'কালকের খাবারের কথা আজ '.Cutoffs::clock('cook_tomorrow_from').' থেকে '.Cutoffs::clockOf('cook_tomorrow_until').' মধ্যে বদলানো যায়।']);
        }
        KitchenServeDay::updateOrCreate(
            ['kitchen_id' => $kitchen->id, 'date' => self::now()->addDay()->toDateString()],
            ['serving' => $serving, 'set_by' => $by?->id],
        );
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

        return [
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
                'editable' => self::toggleOpen($now),
                'opens' => Cutoffs::clock('cook_tomorrow_from'),
                'closes' => Cutoffs::clock('cook_tomorrow_until'),
                'customers' => collect(self::SLOTS)->mapWithKeys(fn (MealSlot $s) => [$s->value => [
                    'label' => $s->label(),
                    'people' => $this->planner->expected($kitchen, $s, $tomorrow)->count(),
                ]])->all(),
            ],
            'menu_until' => Cutoffs::clock('menu_until'),
            'public' => $servingToday ? $this->publicSlots($kitchen, $now) : [],
            // What comes off her price, so the page can show "আপনি পাবেন" while she types.
            'fees' => collect(app(CookFees::class)->rules($kitchen))->map(fn ($r) => ['type' => $r['type'], 'value' => $r['value']])->all(),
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
            [$from, $to] = Cutoffs::ready($slot->value);
            $collect = $boxes->filter(fn (Order $o) => in_array($o->status, [OrderStatus::Booked, OrderStatus::Asking], true) && ! $o->isSelfPickup() && $o->shahidar_id);
            $readyAt = $boxes->whereNotNull('ready_at')->max('ready_at');

            return [
                'meal_slot' => $slot->value,
                'label' => $slot->label(),
                'people' => $waiting->count() + $boxes->whereNotNull('customer_id')->unique('customer_id')->count(),
                'plates' => (int) $waiting->sum(fn (Pairing $p) => $p->customer->plates) + (int) $boxes->sum('plates'),
                'menu' => $post && $post->title !== self::AUTO_TITLE ? $post->title : null,
                'auto_posted' => $post?->title === self::AUTO_TITLE,
                'can_send' => $clock < Cutoffs::time('menu_until'),
                // "গ্রাহকের পছন্দ-অপছন্দ": what today's customers don't eat or like, without names.
                'tastes' => CustomerDay::tastes($waiting->map(fn (Pairing $p) => $p->customer)
                    ->merge(Customer::whereIn('id', $boxes->pluck('customer_id')->filter())->get())->unique('id')),
                'price_taka' => ($p = $post?->price_paisa ?? self::price($kitchen, $slot)) ? intdiv($p, 100) : null,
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
            ];
        })->filter()->values()->all();
    }

    /**
     * "আজ কী রান্না করবেন": posts it for her at her price (owner, 3 Dec: the cook always
     * sets her own price), or changes the dish, price or photos on what she already sent.
     *
     * @param  list<UploadedFile>  $images  0–2 photos; none keeps what is there
     */
    public function sendMenu(Kitchen $kitchen, MealSlot $slot, string $text, int $pricePaisa, array $images, ?User $by, int $extra = 0): Post
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (Cutoffs::passed('menu_until', self::now())) {
            throw ValidationException::withMessages(['text' => 'আজকের রান্নার কথা '.Cutoffs::clockOf('menu_until').' মধ্যে পাঠাতে হয়। আজ আর বদলানো যাবে না।']);
        }
        if (! self::serving($kitchen, BookingPlanner::today())) {
            throw ValidationException::withMessages(['text' => 'আজ আপনি খাবার দিচ্ছেন না।']);
        }
        if ($pricePaisa < 100) {
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }

        if ($extra > 0) {
            FeedRoom::check($kitchen, $slot, $extra, 'extra_plates');
        }
        if ($post = self::todayPost($kitchen, $slot)) {
            return $this->change($post, $text, $pricePaisa, $images, $extra);
        }

        $plates = (int) $this->planner->expected($kitchen, $slot)->sum(fn (Pairing $p) => $p->customer->plates);
        if ($plates < 1) {
            throw ValidationException::withMessages(['text' => 'আজ '.$slot->of().' আপনার কোনো গ্রাহক নেই।']);
        }

        return $this->post($kitchen, $slot, $text, $pricePaisa, $plates + $extra, $images, $by);
    }

    /** Same meal sent again before 10am: new dish, price or photos — and the boxes not yet given follow. */
    private function change(Post $post, string $text, int $pricePaisa, array $images, int $extra = 0): Post
    {
        $stored = [];
        try {
            DB::transaction(function () use ($post, $text, $pricePaisa, $images, $extra, &$stored) {
                // Her regulars' plates plus any for the feed — never below what is already booked.
                $booked = (int) Order::where('post_id', $post->id)->where('status', '!=', OrderStatus::Cancelled)->sum('plates');
                $total = max($booked, FeedRoom::for($post->kitchen, $post->meal_slot)['regular'] + $extra);
                $post->update(['title' => $text, 'price_paisa' => $pricePaisa, 'plates_total' => $total, 'plates_left' => max(0, $total - $booked)]);
                if ($images) {
                    $post->images()->delete();
                    foreach (array_values($images) as $i => $file) {
                        $photo = app(FoodPhotoProcessor::class)->store($file, 'posts/'.$post->id);
                        $stored[] = $photo['path'];
                        $post->images()->create([...$photo, 'sort_order' => $i]);
                    }
                }
                Order::where('post_id', $post->id)->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->get()
                    ->each(function (Order $o) use ($text, $pricePaisa) {
                        $o->title = $text;
                        $o->food_paisa = $pricePaisa * max(1, (int) $o->plates);
                        $o->save(); // the fees are stamped again on the new price
                    });
            });
        } catch (\Throwable $e) {
            if ($stored) {
                Storage::disk(config('filesystems.media_disk'))->delete($stored);
            }
            throw $e;
        }

        return $post->fresh();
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
            $until = Cutoffs::ready($slot->value)[1];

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
                ] : null,
                'can_post' => $room['regular'] === 0 && $room['free'] > 0 && ! $post && $clock < $until,
                'until' => ContactHours::clock($until),
                'price_taka' => ($p = self::price($kitchen, $slot)) ? intdiv($p, 100) : null,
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
        $room = FeedRoom::for($kitchen, $slot);
        if ($room['regular'] > 0) {
            throw ValidationException::withMessages(['plates' => $room['free'] > 0
                ? 'এই বেলায় আপনার নিয়মিত গ্রাহক আছেন — বাড়তি প্লেট ওপরের "কী রান্না করবেন" ফর্মে "সবার জন্য বাড়তি প্লেট" ঘরে দিন।'
                : FeedRoom::why($room, $slot)]);
        }
        if (! self::serving($kitchen, BookingPlanner::today())) {
            throw ValidationException::withMessages(['text' => 'আজ আপনি খাবার দিচ্ছেন না।']);
        }
        if (self::now()->format('H:i') >= Cutoffs::ready($slot->value)[1]) {
            throw ValidationException::withMessages(['text' => 'আজ '.$slot->of().' পোস্ট দেওয়ার সময় পেরিয়ে গেছে।']);
        }
        if ($pricePaisa < 100) {
            throw ValidationException::withMessages(['price_taka' => 'এক প্লেটের দাম লিখুন।']);
        }
        FeedRoom::check($kitchen, $slot, $plates, 'plates');
        if ($kitchen->status !== KitchenStatus::Approved || ! $kitchen->isSetUp()) {
            throw ValidationException::withMessages(['text' => 'আপনার রান্নাঘর এখনো পুরো চালু হয়নি। দাওয়াত টিম ঠিক করে দেবে।']);
        }

        return app(PublishPost::class)->handle($kitchen, [
            'title' => trim(preg_replace('/\s+/u', ' ', $text)),
            'price_taka' => intdiv($pricePaisa, 100),
            'plates_total' => $plates,
            'meal_slot' => $slot->value,
            'available_hours' => 3,
            'reuse_photos' => false,
        ], $images, $by && $by->id !== $kitchen->user_id ? 'shahidar' : 'cook', $by);
    }

    /** "খাবার তৈরি": tells the area manager and marks her ready on today's office round. */
    public function ready(Kitchen $kitchen, MealSlot $slot): int
    {
        [$from, $to] = Cutoffs::ready($slot->value);
        $clock = self::now()->format('H:i');
        if (! $from || $clock < $from || $clock >= $to) {
            throw ValidationException::withMessages(['meal_slot' => $slot->label().'র "খাবার তৈরি" জানানো যায় '.ContactHours::clock($from).' থেকে '.Cutoffs::of(ContactHours::clock($to)).' মধ্যে।']);
        }
        $n = app(CookActions::class)->ready($kitchen, $slot, null);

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
        Kitchen::whereIn('id', Pairing::open()->select('kitchen_id'))->get()
            ->reject(fn (Kitchen $k) => self::serving($k, $today))
            ->each(function (Kitchen $k) use (&$told) {
                foreach (MealSlot::cases() as $slot) {
                    $told += $this->planner->cookOff($k, $slot)->count();
                }
            });

        return $told;
    }

    /** At the admin's reminder time (9am): "আজ কী রান্না করবেন?" to cooks who have not sent it yet. */
    public function remind(): int
    {
        $n = 0;
        foreach ($this->servingToday() as $k) {
            $slots = collect(self::SLOTS)->filter(fn (MealSlot $s) => ! self::todayPost($k, $s) && $this->planner->expected($k, $s)->isNotEmpty());
            if ($slots->isEmpty()) {
                continue;
            }
            $what = $slots->map(fn (MealSlot $s) => $s->label())->implode(' আর ');
            Push::toUser($k->user_id, "আজ {$what}ে কী রান্না করবেন?", Cutoffs::clockOf('menu_until').' মধ্যে অ্যাপে লিখে পাঠান — গ্রাহক দেখে খুশি হবেন।', '/cook', 'cook-menu-'.BookingPlanner::today());
            $n++;
        }

        return $n;
    }

    /** 10am: meals still without a post are posted as "আজকের ঘরের খাবার" so the boxes are booked. */
    public function closeMenus(): int
    {
        $n = 0;
        foreach ($this->servingToday() as $k) {
            foreach (self::SLOTS as $slot) {
                $plates = (int) $this->planner->expected($k, $slot)->sum(fn (Pairing $p) => $p->customer->plates);
                if ($plates < 1 || self::todayPost($k, $slot) || PostForCook::offToday($k->id, $slot)) {
                    continue;
                }
                try {
                    $this->post($k, $slot, self::AUTO_TITLE, self::price($k, $slot), $plates, [], null);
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
        return Post::where('kitchen_id', $kitchen->id)->where('meal_slot', $slot->value)->latest('id')->value('price_paisa')
            ?: Post::where('kitchen_id', $kitchen->id)->latest('id')->value('price_paisa');
    }

    /** What comes off one plate at this price, and what she gets. */
    public static function share(Kitchen $kitchen, int $pricePaisa): array
    {
        $b = app(CookFees::class)->breakdown($kitchen, $pricePaisa);

        return ['fee_paisa' => $b['platform'] + $b['delivery'], 'cook_paisa' => $b['cook']];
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

    private function post(Kitchen $kitchen, MealSlot $slot, string $title, ?int $price, int $plates, array $images, ?User $by): Post
    {
        if (! $price) {
            // Only the 10am post can get here: she has never sent a price.
            User::role(Roles::ADMIN)->pluck('id')->each(fn ($id) => Push::toUser($id, "{$kitchen->display_name}-এর আজকের খাবার যায়নি",
                'উনি কখনো দাম দিয়ে খাবার পাঠাননি, তাই '.Cutoffs::clock('menu_until').'য় নিজে থেকে পোস্ট করা গেল না। ওনার সাথে কথা বলুন।', '/admin/kitchens/'.$kitchen->id.'/edit', 'kitchen-price-'.$kitchen->id));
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
            'available_hours' => 3,
            // Today's dish is new: yesterday's photo would show the wrong food.
            'reuse_photos' => false,
        ], $images, $by ? ($by->id === $kitchen->user_id ? 'cook' : 'shahidar') : 'auto', $by);
        if (! $by) {
            Push::toUser($kitchen->user_id, 'আজ '.$slot->of().' রান্নার কথা আসেনি',
                Cutoffs::clockOf('menu_until').' মধ্যে না আসায় "'.self::AUTO_TITLE.'" নামে আপনার আগের দামে গ্রাহককে জানানো হয়েছে। খাবার যথারীতি যাবে।', '/cook', 'cook-auto-'.$post->id);
        }

        return $post;
    }

    /** @return Collection<int, Order> */
    private function todayOrders(Kitchen $kitchen, MealSlot $slot): Collection
    {
        return Order::where('kitchen_id', $kitchen->id)->whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value)->get();
    }

    /** @return Collection<int, Kitchen> */
    private function servingToday(): Collection
    {
        $today = BookingPlanner::today();

        return Kitchen::whereIn('id', Pairing::open()->select('kitchen_id'))->with('user')->get()
            ->filter(fn (Kitchen $k) => self::serving($k, $today));
    }
}
