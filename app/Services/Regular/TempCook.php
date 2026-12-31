<?php

namespace App\Services\Regular;

use App\Actions\PairCustomer;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Models\PairingTemp;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Exceptions\DayOverride;
use App\Services\Kitchens\CookDay;
use App\Services\Money\BoxCost;
use App\Services\Money\CustomerPrice;
use App\Services\Money\Offers;
use App\Services\Money\PayModes;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Services\Settings\Cutoffs;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner (20 Dec): a customer (home or office) goes to another cook for one day or a few, then
 * back to their own cook by themselves. It is the usual pairing change (App\Actions\PairCustomer)
 * done twice — on the way in and on the way back — so every rule that follows a pair (booking,
 * menus, office rounds, the cook's count, bills) follows it too.
 *
 * A pair starting tomorrow switches at "কাল খাবার দেবেন?" time (cook_tomorrow_from), so the new
 * cook sees her extra plates when she plans tomorrow; it goes back the same way on its last day.
 */
final class TempCook
{
    public const MAX_DAYS = 30;

    public function __construct(private readonly PairCustomer $pair) {}

    private static function today(): string
    {
        return BookingPlanner::today();
    }

    private static function bn(int|string $n): string
    {
        return Order::banglaDigits((string) $n);
    }

    /** What the customer would pay for one plate from this cook, against their highest; null when they set none. @return array{price: int, max: int}|null */
    public static function priceGap(Customer $customer, Kitchen $kitchen): ?array
    {
        if (! $customer->max_price_paisa || PayModes::flatFor($customer) !== null) {
            return null; // F262: a flat-price customer pays the same whoever cooks
        }
        $food = collect(CookDay::SLOTS)->map(fn (MealSlot $s) => (int) CookDay::price($kitchen, $s))->max();
        if (! $food) {
            return null;
        }
        $price = $food + CustomerPrice::deliveryFor($customer, $kitchen) + BoxCost::customerPerPlate();

        return $price > $customer->max_price_paisa ? ['price' => $price, 'max' => (int) $customer->max_price_paisa] : null;
    }

    public function plan(Customer $customer, Kitchen $kitchen, User $shahidar, string $from, int $days, string $reason, User $by,
        bool $moveToday = false, bool $coverPrice = false): PairingTemp
    {
        $current = $customer->pairing()->first();
        $reason = trim($reason);
        $errors = match (true) {
            ! $current => 'এই গ্রাহকের এখন কোনো জুটি নেই — আগে জুটি বাঁধুন।',
            $current->kitchen_id === $kitchen->id => 'ইনিই এখনকার গৃহিণী — অন্য কাউকে বেছে নিন।',
            ! $kitchen->isApproved() => 'এই রান্নাঘর এখন অনুমোদিত নয়।',
            $days < 1 || $days > self::MAX_DAYS => 'দিন ১ থেকে '.self::bn(self::MAX_DAYS).'-এর মধ্যে দিন।',
            $from < self::today() => 'আজ বা পরের কোনো দিন থেকে শুরু করুন।',
            mb_strlen($reason) < 3 => 'কারণ লিখুন।',
            ! $shahidar->isShahidar() || ! $shahidar->servesArea($customer->area_id) => 'এই এলাকা ম্যানেজার গ্রাহকের এলাকায় কাজ করেন না।',
            PairingTemp::open()->where('customer_id', $customer->id)->exists() => 'এই গ্রাহকের একটা অস্থায়ী গৃহিণী আগে থেকেই ঠিক করা আছে — আগে সেটা বাতিল করুন।',
            ! $kitchen->isFreeForRegular($customer) => $kitchen->display_name.'-এর নিয়মিত গ্রাহকের প্লেট ভরা — রান্নাঘরে "দিনে কত প্লেট" বাড়িয়ে নিন।',
            default => null,
        };
        if ($errors) {
            throw ValidationException::withMessages(['kitchen_id' => $errors]);
        }

        $temp = DB::transaction(function () use ($customer, $kitchen, $shahidar, $from, $days, $reason, $by, $moveToday, $coverPrice, $current) {
            $ends = Carbon::parse($from)->addDays($days - 1)->toDateString();
            $grant = null;
            if ($coverPrice && ($gap = self::priceGap($customer, $kitchen))) {
                $max = intdiv($gap['max'], 100);
                $offer = Offer::firstOrCreate(['cap_plate_paisa' => $gap['max'], 'food_pct' => 0, 'delivery_pct' => 0, 'cook_fee_pct' => 0, 'active' => true],
                    ['name' => 'প্লেট সর্বোচ্চ ৳'.self::bn($max)]);
                $grant = app(Offers::class)->grant($offer, $customer, $from, $days, $by);
            }

            return PairingTemp::create([
                'customer_id' => $customer->id, 'kitchen_id' => $kitchen->id, 'shahidar_id' => $shahidar->id,
                'back_kitchen_id' => $current->kitchen_id, 'back_shahidar_id' => $current->shahidar_id,
                'starts_on' => $from, 'ends_on' => $ends, 'reason' => mb_substr($reason, 0, 255),
                'move_today' => $moveToday && $from === self::today(), 'offer_grant_id' => $grant?->id, 'created_by' => $by->id,
            ]);
        });
        $this->tell($temp, 'planned');
        $this->tick();

        return $temp->fresh();
    }

    /** Due switches, both ways. Runs every few minutes; doing it twice changes nothing. */
    public function tick(): int
    {
        $today = self::today();
        $tomorrow = Carbon::parse($today)->addDay()->toDateString();
        $afternoon = Cutoffs::passed('cook_tomorrow_from');
        $n = 0;

        PairingTemp::where('status', 'planned')
            ->where(fn ($q) => $q->whereDate('starts_on', '<=', $today)->when($afternoon, fn ($q) => $q->orWhereDate('starts_on', $tomorrow)))
            ->get()->each(function (PairingTemp $t) use (&$n) {
                $this->start($t);
                $n++;
            });
        PairingTemp::where('status', 'active')
            ->where(fn ($q) => $q->whereDate('ends_on', '<', $today)->when($afternoon, fn ($q) => $q->orWhereDate('ends_on', $today)))
            ->get()->each(function (PairingTemp $t) use (&$n) {
                $this->finish($t, null, 'অস্থায়ী সময় শেষ');
                $n++;
            });

        return $n;
    }

    private function by(PairingTemp $t): User
    {
        return User::find($t->created_by) ?? User::role(Roles::ADMIN)->firstOrFail();
    }

    public function start(PairingTemp $t): void
    {
        $customer = $t->customer;
        $current = $customer?->pairing()->first();
        if (! $current) {
            $t->forceFill(['status' => 'cancelled', 'ended_at' => now(), 'end_note' => 'শুরুর সময় গ্রাহকের কোনো জুটি ছিল না'])->save();

            return;
        }
        $by = $this->by($t);
        $startsToday = $t->starts_on->toDateString() <= self::today();
        try {
            $pairing = ($this->pair)($customer, $t->kitchen, $t->shahidar, $by,
                'অস্থায়ী গৃহিণী ('.$t->span().'): '.$t->reason, [], false, bookToday: $startsToday && $t->move_today);
        } catch (ValidationException $e) {
            $t->forceFill(['status' => 'cancelled', 'ended_at' => now(), 'end_note' => 'শুরু হয়নি: '.collect($e->errors())->flatten()->first()])->save();
            CxIssues::raise('temp_cook', 'অস্থায়ী গৃহিণী শুরু হয়নি: '.($customer->user?->name ?: 'গ্রাহক'), $t->end_note, ['customer_id' => $customer->id]);

            return;
        }
        $t->forceFill(['status' => 'active', 'pairing_id' => $pairing->id, 'started_at' => now(),
            'back_kitchen_id' => $current->kitchen_id, 'back_shahidar_id' => $current->shahidar_id])->save();

        if ($startsToday && $t->move_today) {
            $this->moveToday($t, $current->kitchen_id, $by);
        }
        $this->tell($t, 'started');
    }

    /** Today's boxes still with the usual cook go to the stand-in (cancelled there, booked here). */
    private function moveToday(PairingTemp $t, int $oldKitchenId, User $by): void
    {
        $orders = Order::where('customer_id', $t->customer_id)->whereDate('service_date', self::today())->where('kitchen_id', $oldKitchenId)
            ->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->get();
        $notes = [];
        foreach ($orders as $o) {
            app(BookingPlanner::class)->cancel($o, 'admin', 'অস্থায়ী গৃহিণী: '.$t->reason);
            Push::toUser($o->kitchen?->user_id, 'আজ '.$o->meal_slot->of().' এক বক্স কম', 'একজন গ্রাহকের আজকের খাবার অন্য গৃহিণী দেবেন — '.self::bn($o->plates).' প্লেট কম লাগবে।', '/cook', 'temp-less-'.$o->id);
            try {
                app(DayOverride::class)->customerToday($t->customer->fresh(), $o->meal_slot, true, $by, 'অস্থায়ী গৃহিণী: '.$t->reason);
            } catch (ValidationException $e) {
                $notes[] = $o->meal_slot->label().': '.collect($e->errors())->flatten()->first();
            }
        }
        if ($notes) {
            $t->forceFill(['end_note' => mb_substr('আজকের বক্স সরানো যায়নি — '.implode(' ', $notes), 0, 255)])->save();
            CxIssues::raise('temp_cook', 'অস্থায়ী গৃহিণী: আজকের বক্স নতুন গৃহিণীর কাছে বুক হয়নি', implode("\n", $notes), ['customer_id' => $t->customer_id]);
        }
    }

    /** Back to the usual cook now (or the plan dropped, if it has not started). */
    public function finish(PairingTemp $t, ?User $by, string $note): void
    {
        if ($t->status === 'planned') {
            $t->forceFill(['status' => 'cancelled', 'ended_at' => now(), 'end_note' => $note])->save();
            $this->endOffer($t);
            $this->tell($t, 'cancelled');

            return;
        }
        if ($t->status !== 'active') {
            return;
        }
        $customer = $t->customer;
        $current = $customer?->pairing()->first();
        if (! $current || $current->id !== $t->pairing_id) {
            // Someone changed the pair meanwhile: that choice stands.
            $t->forceFill(['status' => 'superseded', 'ended_at' => now(), 'end_note' => 'মাঝে জুটি বদলানো হয়েছে — আগের গৃহিণীর কাছে ফেরানো হয়নি'])->save();
            $this->endOffer($t);

            return;
        }
        $back = $t->backKitchen;
        $am = $t->backShahidar && $t->backShahidar->isShahidar() && $t->backShahidar->servesArea($customer->area_id) ? $t->backShahidar : $t->shahidar;
        try {
            ($this->pair)($customer, $back, $am, $by ?? $this->by($t), $note.' — আবার '.$back->display_name, [], true,
                bookToday: $t->ends_on->toDateString() < self::today());
        } catch (\Throwable $e) {
            $msg = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : 'আগের গৃহিণীকে পাওয়া যায়নি';
            $t->forceFill(['status' => 'superseded', 'ended_at' => now(), 'end_note' => 'ফেরানো যায়নি: '.$msg])->save();
            CxIssues::raise('temp_cook', 'অস্থায়ী গৃহিণী: আগের গৃহিণীর কাছে ফেরানো যায়নি — '.($customer->user?->name ?: 'গ্রাহক'), $msg.' — জুটি পাতা থেকে নতুন জুটি বাঁধুন।', ['customer_id' => $customer->id]);

            return;
        }
        $t->forceFill(['status' => 'returned', 'ended_at' => now(), 'end_note' => $note])->save();
        if ($by) {
            $this->endOffer($t); // ended early: the rest of the price help goes too
        }
        $this->tell($t, 'returned');
    }

    private function endOffer(PairingTemp $t): void
    {
        if ($t->offer_grant_id) {
            OfferGrant::whereKey($t->offer_grant_id)->whereDate('to_date', '>=', self::today())
                ->update(['to_date' => Carbon::parse(self::today())->subDay()->toDateString()]);
        }
    }

    /** Who is told what. The cooks never learn the customer's name (as with every pair). */
    private function tell(PairingTemp $t, string $what): void
    {
        $t->loadMissing(['customer.user', 'kitchen', 'backKitchen']);
        $span = $t->span();
        $name = $t->customer?->user?->name ?: 'গ্রাহক';
        $plates = self::bn(max(1, (int) $t->customer?->plates));
        $stand = $t->kitchen?->display_name;
        $own = $t->backKitchen?->display_name ?? 'আগের গৃহিণী';
        match ($what) {
            'planned' => [
                Push::toUser($t->customer?->user_id, 'কয়েক দিন অন্য গৃহিণীর খাবার', "{$span} আপনার খাবার দেবেন {$stand}। তারপর আবার {$own}।", '/regular', 'temp-'.$t->id),
                Push::toUser($t->kitchen?->user_id, 'কয়েক দিন একজন বাড়তি গ্রাহক', "{$span} একজন নিয়মিত গ্রাহক ({$plates} প্লেট) আপনার খাবার নেবেন।", '/cook', 'temp-in-'.$t->id),
                Push::toUser($t->backKitchen?->user_id, 'কয়েক দিন একজন গ্রাহক কম', "{$span} আপনার একজন নিয়মিত গ্রাহকের খাবার অন্য গৃহিণী দেবেন ({$plates} প্লেট কম)। তারপর আবার আপনার কাছে।", '/cook', 'temp-out-'.$t->id),
                $t->shahidar_id !== $t->back_shahidar_id ? Push::toUser($t->shahidar_id, 'কয়েক দিন নতুন গ্রাহক', "{$span} {$name}-এর বক্স আপনি দেবেন — {$stand}-এর কাছ থেকে।", '/shahidar', 'temp-am-'.$t->id) : null,
                Push::toUser($t->back_shahidar_id, 'গ্রাহকের অস্থায়ী গৃহিণী', "{$span} {$name}-এর খাবার দেবেন {$stand}।", '/shahidar', 'temp-am-back-'.$t->id),
            ],
            'cancelled' => [
                Push::toUser($t->customer?->user_id, 'অস্থায়ী গৃহিণী বাতিল', "আপনার খাবার আগের মতোই দেবেন {$own}।", '/regular', 'temp-'.$t->id),
                Push::toUser($t->kitchen?->user_id, 'বাড়তি গ্রাহক আর আসছেন না', "{$span} যে গ্রাহকের খাবার দেওয়ার কথা ছিল, তা বাতিল হয়েছে।", '/cook', 'temp-in-'.$t->id),
                Push::toUser($t->backKitchen?->user_id, 'আপনার গ্রাহক আপনার কাছেই', 'যে গ্রাহকের কয়েক দিন অন্য গৃহিণীর কাছে যাওয়ার কথা ছিল, তিনি আপনার কাছেই থাকছেন।', '/cook', 'temp-out-'.$t->id),
            ],
            'returned' => [
                Push::toUser($t->customer?->user_id, 'আবার আপনার গৃহিণীর খাবার', "এখন থেকে আবার {$own}-এর খাবার।", '/regular', 'temp-'.$t->id),
                Push::toUser($t->backKitchen?->user_id, 'আপনার গ্রাহক ফিরেছেন', "যে নিয়মিত গ্রাহক কয়েক দিন অন্য গৃহিণীর খাবার নিচ্ছিলেন, তিনি আবার আপনার কাছে ({$plates} প্লেট)।", '/cook', 'temp-out-'.$t->id),
            ],
            default => null,
        };
    }
}
