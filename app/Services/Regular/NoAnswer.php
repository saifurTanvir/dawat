<?php

namespace App\Services\Regular;

use App\Enums\MealSlot;
use App\Models\AppSetting;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\KitchenDayOff;
use App\Models\MealChoice;
use App\Models\MealConfirm;
use App\Models\Order;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Services\Settings\Cutoffs;
use Carbon\CarbonInterface;

/**
 * F266 (owner, 1 Jan): what happens when nobody says anything.
 *
 * Customer (by "কাল নেবেন?" closing, 8pm–12am): `skip` (the default) — only a meal they said yes
 * to goes; unanswered, it is skipped at midnight and they hear it. `goes` — unanswered means yes (as before).
 * Cook (by menu_until): `off` (the default) — no menu, no food that meal; she and her customers
 * hear it. `repeat` — her last menu (dish and price) goes again.
 *
 * One rule for everyone (admin → সময়সীমা), and a customer or a cook can have the other one.
 * Both count from `from` (a day), so a change never surprises the night it goes live.
 */
final class NoAnswer
{
    public const KEY = 'no_answer_rules';

    public const CUSTOMER = ['skip' => 'না জানালে খাবার যাবে না', 'goes' => 'না জানালেও খাবার যাবে'];

    public const COOK = ['off' => 'মেনু না দিলে খাবার যাবে না', 'repeat' => 'মেনু না দিলে আগের দিনের মেনু যাবে'];

    public const SKIP_NOTE = 'রাতে "নেব" জানাননি — নিয়ম অনুযায়ী খাবার যাবে না';

    /** @return array{customer: string, cook: string, from: string} */
    public static function rules(): array
    {
        $s = (array) AppSetting::get(self::KEY, []);

        return [
            'customer' => array_key_exists($s['customer'] ?? '', self::CUSTOMER) ? $s['customer'] : 'skip',
            'cook' => array_key_exists($s['cook'] ?? '', self::COOK) ? $s['cook'] : 'off',
            'from' => (string) ($s['from'] ?? '2000-01-01'),
        ];
    }

    public static function save(string $customer, string $cook, string $from, ?User $by = null): void
    {
        AppSetting::put(self::KEY, [
            'customer' => array_key_exists($customer, self::CUSTOMER) ? $customer : 'skip',
            'cook' => array_key_exists($cook, self::COOK) ? $cook : 'off',
            'from' => $from,
        ], $by);
    }

    /** The rule counts for this service day. */
    public static function counts(string $date): bool
    {
        return config('dawat.no_answer') && $date >= self::rules()['from'];
    }

    public static function customerRule(Customer $customer): string
    {
        return array_key_exists((string) $customer->no_answer, self::CUSTOMER) ? $customer->no_answer : self::rules()['customer'];
    }

    public static function cookRule(Kitchen $kitchen): string
    {
        return array_key_exists((string) $kitchen->no_menu, self::COOK) ? $kitchen->no_menu : self::rules()['cook'];
    }

    /** Must this customer say yes to eat on this day? */
    public static function mustConfirm(Customer $customer, string $date): bool
    {
        return self::counts($date) && self::customerRule($customer) === 'skip';
    }

    public static function confirmed(Customer $customer, string $date, MealSlot $slot): bool
    {
        return MealConfirm::where('customer_id', $customer->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->exists();
    }

    public static function confirm(Customer $customer, string $date, MealSlot $slot, ?User $by): void
    {
        MealConfirm::firstOrCreate(
            ['customer_id' => $customer->id, 'service_date' => $date, 'meal_slot' => $slot->value],
            ['by_user_id' => $by?->id],
        );
    }

    public static function unconfirm(Customer $customer, string $date, MealSlot $slot): void
    {
        MealConfirm::where('customer_id', $customer->id)->whereDate('service_date', $date)->where('meal_slot', $slot->value)->delete();
    }

    /**
     * At midnight: today's meals nobody said yes to are skipped (customers on `skip`) and they hear it.
     * Only where a menu is there — a cook who is not cooking tells them herself.
     *
     * @return int meals skipped
     */
    public function applyCustomers(BookingPlanner $planner, string $today): int
    {
        if (! self::counts($today)) {
            return 0;
        }
        $n = 0;
        CookMenu::whereDate('date', $today)->with('kitchen')->get()->each(function (CookMenu $menu) use ($planner, $today, &$n) {
            if (! $menu->kitchen || KitchenDayOff::where('kitchen_id', $menu->kitchen_id)->whereDate('date', $today)->where('meal_slot', $menu->meal_slot->value)->exists()) {
                return;
            }
            foreach ($planner->expected($menu->kitchen, $menu->meal_slot, $today) as $p) {
                $c = $p->customer;
                if (! $c || ! self::mustConfirm($c, $today) || self::confirmed($c, $today, $menu->meal_slot)
                    || MealChoice::where('customer_id', $c->id)->whereDate('service_date', $today)->where('meal_slot', $menu->meal_slot->value)->where('choice', 'extra')->exists()) {
                    continue;
                }
                MealChoice::updateOrCreate(
                    ['customer_id' => $c->id, 'service_date' => $today, 'meal_slot' => $menu->meal_slot->value],
                    ['choice' => 'skip', 'wish' => null, 'menu_title' => null, 'kitchen_id' => $p->kitchen_id, 'shahidar_id' => $p->shahidar_id,
                        'status' => 'handled', 'handled_at' => now(), 'handled_note' => self::SKIP_NOTE],
                );
                Push::toUser($c->user_id, 'আজ '.$menu->meal_slot->of().' খাবার যাচ্ছে না',
                    'কাল রাতে "নেব" জানাননি, তাই নিয়ম অনুযায়ী আজ '.$menu->meal_slot->of().' খাবার যাবে না। লাগলে এলাকা ম্যানেজার বা দাওয়াতকে ফোন করুন।',
                    '/regular', 'no-answer-'.$c->id.'-'.$today.'-'.$menu->meal_slot->value);
                $n++;
            }
        });

        return $n;
    }

    /**
     * At menu_until, a meal with customers and no menu: `off` — no food (a day off for that meal,
     * applied at midnight); `repeat` — her last menu again. Null: the rule does not count yet.
     */
    public function closeCook(Kitchen $kitchen, MealSlot $slot, string $date, BookingPlanner $planner): ?string
    {
        if (! self::counts($date)) {
            return null;
        }
        if (self::cookRule($kitchen) === 'repeat') {
            $last = CookMenu::where('kitchen_id', $kitchen->id)->where('meal_slot', $slot->value)->whereDate('date', '<', $date)->latest('date')->first();
            if (! $last) {
                return null; // nothing to repeat: as before
            }
            CookMenu::create([
                'kitchen_id' => $kitchen->id, 'date' => $date, 'meal_slot' => $slot, 'title' => $last->title,
                'price_paisa' => $last->price_paisa, 'images' => $last->images, 'auto' => true,
            ]);
            Push::toUser($kitchen->user_id, 'কাল '.$slot->of().' রান্নার কথা আসেনি',
                Cutoffs::clockOf('menu_until', $kitchen).' মধ্যে না আসায় আগের মেনু "'.$last->title.'" (৳'.Order::banglaDigits((string) intdiv((int) $last->price_paisa, 100)).') গ্রাহককে জানানো হয়েছে — কাল এটাই রান্না করুন।',
                '/cook', 'menu-repeat-'.$kitchen->id.'-'.$date.'-'.$slot->value);

            return 'repeat';
        }

        KitchenDayOff::firstOrCreate(['kitchen_id' => $kitchen->id, 'date' => $date, 'meal_slot' => $slot->value], ['reason' => 'no_menu']);
        Push::toUser($kitchen->user_id, 'কাল '.$slot->of().' রান্না নেই',
            Cutoffs::clockOf('menu_until', $kitchen).' মধ্যে কালকের মেনু না আসায় কাল '.$slot->of().' আপনার গ্রাহকদের খাবার যাবে না।',
            '/cook', 'menu-off-'.$kitchen->id.'-'.$date.'-'.$slot->value);
        if (CookDay::now()->format('H:i') < '22:30') {
            foreach ($planner->expected($kitchen, $slot, $date) as $p) {
                Push::toUser($p->customer->user_id, 'কাল '.$slot->of().' খাবার যাবে না',
                    'আপনার গৃহিণী কালকের মেনু দেননি, তাই কাল '.$slot->of().' খাবার যাবে না। দাওয়াত অন্য ব্যবস্থা করলে জানাবে।',
                    '/regular', 'menu-off-c-'.$p->customer_id.'-'.$date.'-'.$slot->value);
            }
        }

        return 'off';
    }

    /** Text for the customer's screen and the night's menu message. */
    public static function customerLine(Customer $customer): string
    {
        return 'নেবেন কি না আজ '.Cutoffs::clockOf('customer_tomorrow_until', $customer).' মধ্যে অ্যাপে "নেব" দিন — না জানালে খাবার যাবে না।';
    }

    public static function dateOf(CarbonInterface|string $d): string
    {
        return $d instanceof CarbonInterface ? $d->toDateString() : substr((string) $d, 0, 10);
    }
}
