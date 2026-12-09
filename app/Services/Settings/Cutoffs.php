<?php

namespace App\Services\Settings;

use App\Models\AppSetting;
use App\Models\BotFact;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Support\ContactHours;
use App\Support\DhakaTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Time limits for cooks and customers, set by the admin ("সময়সীমা" page).
 * The defaults are the times the app used before they could be changed.
 *
 * Clock times are "HH:MM" in Dhaka time; "24:00" means midnight at the end of the day.
 */
class Cutoffs
{
    public const KEY = 'cutoffs';

    public const DEFAULTS = [
        // Cook: "কাল খাবার দেবেন?" can be changed from … until … the day before.
        'cook_tomorrow_from' => '15:00',
        'cook_tomorrow_until' => '21:00',
        // F162 (owner, 7 Dec): tomorrow's menu, the day before — a reminder, then the last time to
        // send it (after that her last price is used); it is posted (boxes booked) next morning.
        'menu_reminder' => '20:30',
        'menu_until' => '21:00',
        'menu_publish' => '07:00',
        // Cook: "খাবার তৈরি" window per meal; also the last time for a feed post of that meal.
        'ready_lunch_from' => '10:00',
        'ready_lunch_to' => '14:00',
        'ready_dinner_from' => '17:00',
        'ready_dinner_to' => '21:00',
        // Cook: "দিতে পারছি না" on a feed order, minutes after it came.
        'decline_minutes' => 10,
        // Customer: "কাল খাবার নেবেন?" and a day off for tomorrow, until … today.
        'customer_tomorrow_until' => '22:00',
        // Customer: how many days ahead a whole day off can be set.
        'customer_days_ahead' => 14,
        // Customer: minutes to answer when the price is above their limit (F30).
        'price_ask_minutes' => 45,
    ];

    public const LABELS = [
        'cook_tomorrow_from' => '"কাল খাবার দেবেন?" বদলানো শুরু',
        'cook_tomorrow_until' => '"কাল খাবার দেবেন?" বদলানোর শেষ সময়',
        'menu_reminder' => 'কালকের রান্নার কথার রিমাইন্ডার (আগের দিন)',
        'menu_until' => 'কালকের রান্নার কথা পাঠানোর শেষ সময় (আগের দিন)',
        'menu_publish' => 'সকালে পোস্ট ও বক্স বুক হওয়ার সময়',
        'ready_lunch_from' => 'দুপুরের "খাবার তৈরি" শুরু',
        'ready_lunch_to' => 'দুপুরের "খাবার তৈরি" শেষ',
        'ready_dinner_from' => 'রাতের "খাবার তৈরি" শুরু',
        'ready_dinner_to' => 'রাতের "খাবার তৈরি" শেষ',
        'decline_minutes' => 'ফিডের অর্ডারে "দিতে পারছি না" (মিনিট)',
        'customer_tomorrow_until' => 'গ্রাহকের "কাল নেবেন?" ও কালকের ছুটির শেষ সময়',
        'customer_days_ahead' => 'গ্রাহক কত দিন আগে পর্যন্ত ছুটি দিতে পারেন (দিন)',
        'price_ask_minutes' => 'দাম সীমার বেশি হলে উত্তরের সময় (মিনিট)',
    ];

    public const TIME_KEYS = [
        'cook_tomorrow_from', 'cook_tomorrow_until', 'menu_reminder', 'menu_until', 'menu_publish',
        'ready_lunch_from', 'ready_lunch_to', 'ready_dinner_from', 'ready_dinner_to', 'customer_tomorrow_until',
    ];

    public const NUMBER_KEYS = ['decline_minutes', 'customer_days_ahead', 'price_ask_minutes'];

    /** F177 (owner, 9 Dec): the times the admin can set for one cook instead of everyone's. */
    public const COOK_KEYS = [
        'cook_tomorrow_from', 'cook_tomorrow_until', 'menu_reminder', 'menu_until', 'menu_publish',
        'ready_lunch_from', 'ready_lunch_to', 'ready_dinner_from', 'ready_dinner_to', 'decline_minutes',
    ];

    /** F177: … and for one customer. */
    public const CUSTOMER_KEYS = ['customer_tomorrow_until', 'customer_days_ahead', 'price_ask_minutes'];

    /** @return array<string, string|int> */
    public static function all(): array
    {
        $defaults = self::DEFAULTS;
        $defaults['price_ask_minutes'] = (int) config('dawat.orders.ask_minutes', 45);

        return [...$defaults, ...array_intersect_key(AppSetting::get(self::KEY), $defaults)];
    }

    /**
     * F177: this cook's or customer's own value, when the admin set one; else everyone's.
     */
    public static function time(string $key, Kitchen|Customer|null $who = null): string
    {
        // F162: the night the new times began (7 Dec), tomorrow's menu and answers stay open until midnight.
        $grace = self::GRACE[now(DhakaTime::TZ)->toDateString()][$key] ?? null;

        return $grace ?? (string) (self::own($key, $who) ?? self::all()[$key]);
    }

    /** F177: the value set for this person alone, if any. */
    public static function own(string $key, Kitchen|Customer|null $who): string|int|null
    {
        if ($who === null || ! in_array($key, $who instanceof Kitchen ? self::COOK_KEYS : self::CUSTOMER_KEYS, true)) {
            return null;
        }

        return ($who->cutoffs ?? [])[$key] ?? null;
    }

    /** F177: everyone's times with this person's own on top. @return array<string, string|int> */
    public static function forPerson(Kitchen|Customer $who): array
    {
        $all = self::all();
        foreach ($all as $k => $v) {
            $all[$k] = self::own($k, $who) ?? $v;
        }

        return $all;
    }

    /**
     * F177: saves one person's own times; an empty value means "as for everyone". Checked like the
     * admin's page, with everyone's times for the rest.
     *
     * @param  array<string, mixed>  $data
     * @return list<string> what is wrong; empty when saved
     */
    public static function savePerson(Kitchen|Customer $who, array $data): array
    {
        $keys = $who instanceof Kitchen ? self::COOK_KEYS : self::CUSTOMER_KEYS;
        $own = [];
        foreach ($keys as $k) {
            $v = $data[$k] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (in_array($k, self::TIME_KEYS, true) && preg_match('/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', (string) $v)) {
                $own[$k] = (string) $v;
            } elseif (in_array($k, self::NUMBER_KEYS, true) && is_numeric($v)) {
                $own[$k] = (int) $v;
            }
        }
        $merged = [...self::all(), ...$own];
        $errors = self::problems($merged);
        if ($errors !== []) {
            return $errors;
        }
        $who->forceFill(['cutoffs' => $own ?: null])->save();

        return [];
    }

    /** F177: is it this minute now for everyone, or for any cook with her own time? For the scheduler. */
    public static function isNowForAnyone(string $key, ?Carbon $at = null): bool
    {
        if (self::isNow($key, $at)) {
            return true;
        }
        $clock = ($at ?? now(DhakaTime::TZ))->format('H:i');

        return in_array($key, self::COOK_KEYS, true)
            && Kitchen::whereNotNull('cutoffs')->pluck('cutoffs')->contains(fn ($c) => ($c[$key] ?? null) === $clock);
    }

    /** One-off later limits for a night when the rules changed. */
    private const GRACE = [
        '2026-12-07' => ['cook_tomorrow_until' => '24:00', 'menu_until' => '24:00', 'customer_tomorrow_until' => '24:00'],
    ];

    public static function number(string $key, Kitchen|Customer|null $who = null): int
    {
        return (int) (self::own($key, $who) ?? self::all()[$key]);
    }

    /** "সকাল ১০টা", "রাত ১২টা". */
    public static function clock(string $key, Kitchen|Customer|null $who = null): string
    {
        return ContactHours::clock(self::time($key, $who));
    }

    /** "সকাল ১০টার", "সকাল ১০:৩০-এর" — for "…-এর মধ্যে". */
    public static function clockOf(string $key, Kitchen|Customer|null $who = null): string
    {
        return self::of(self::clock($key, $who));
    }

    /** "সকাল ৭টায়", "রাত ৮:৩০-এ" — for "…-এ পোস্ট হবে". */
    public static function at(string $key, Kitchen|Customer|null $who = null): string
    {
        $clock = self::clock($key, $who);

        return str_ends_with($clock, 'টা') ? $clock.'য়' : $clock.'-এ';
    }

    /** "রাত ৯টা" → "রাত ৯টার"; "সকাল ১১:৩০" → "সকাল ১১:৩০-এর". */
    public static function of(string $clock): string
    {
        return str_ends_with($clock, 'টা') ? $clock.'র' : $clock.'-এর';
    }

    /** @return array{0: ?string, 1: ?string} "খাবার তৈরি" window for lunch or dinner; nulls for other meals. */
    public static function ready(string $slot, ?Kitchen $who = null): array
    {
        if (! in_array($slot, ['lunch', 'dinner'], true)) {
            return [null, null];
        }

        return [self::time('ready_'.$slot.'_from', $who), self::time('ready_'.$slot.'_to', $who)];
    }

    /** Has the clock reached this limit today? "24:00" is never reached before midnight. */
    public static function passed(string $key, ?Carbon $at = null, Kitchen|Customer|null $who = null): bool
    {
        return ($at ?? now(DhakaTime::TZ))->format('H:i') >= self::time($key, $who);
    }

    /** Is it this minute now? For jobs that run at an admin-set time. */
    public static function isNow(string $key, ?Carbon $at = null, Kitchen|Customer|null $who = null): bool
    {
        return ($at ?? now(DhakaTime::TZ))->format('H:i') === self::time($key, $who);
    }

    /**
     * Saves the admin's times. Checked before saving: each window opens before it closes.
     *
     * @param  array<string, mixed>  $data
     * @return list<string> what is wrong, in Bangla; empty when saved
     */
    public static function save(array $data, ?User $by): array
    {
        $new = self::all();
        foreach (self::TIME_KEYS as $k) {
            if (isset($data[$k]) && preg_match('/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', (string) $data[$k])) {
                $new[$k] = (string) $data[$k];
            }
        }
        foreach (self::NUMBER_KEYS as $k) {
            if (isset($data[$k]) && is_numeric($data[$k])) {
                $new[$k] = (int) $data[$k];
            }
        }

        $errors = self::problems($new);
        if ($errors !== []) {
            return $errors;
        }

        AppSetting::put(self::KEY, $new, $by);
        // The chat bot quotes these times.
        Cache::forget(BotFact::CACHE);

        return [];
    }

    /** @param  array<string, string|int>  $s @return list<string> */
    public static function problems(array $s): array
    {
        $c = fn (string $k) => ContactHours::clock((string) $s[$k]);
        $out = [];
        if ($s['cook_tomorrow_from'] >= $s['cook_tomorrow_until']) {
            $out[] = '"কাল খাবার দেবেন?" বদলানো শুরু ('.$c('cook_tomorrow_from').') শেষের ('.$c('cook_tomorrow_until').') আগে হতে হবে।';
        }
        if ($s['menu_reminder'] >= $s['menu_until']) {
            $out[] = 'রিমাইন্ডার ('.$c('menu_reminder').') রান্নার কথা পাঠানোর শেষ সময়ের ('.$c('menu_until').') আগে হতে হবে।';
        }
        foreach (['lunch' => 'দুপুরের', 'dinner' => 'রাতের'] as $slot => $name) {
            if ($s["ready_{$slot}_from"] >= $s["ready_{$slot}_to"]) {
                $out[] = $name.' "খাবার তৈরি" শুরু শেষের আগে হতে হবে।';
            }
        }
        // F162: the menu is for tomorrow, sent the evening before; customers decide after seeing it.
        if ($s['menu_until'] > $s['customer_tomorrow_until']) {
            $out[] = 'কালকের রান্নার কথার শেষ সময় ('.$c('menu_until').') গ্রাহকের "কাল নেবেন?"-এর শেষ সময়ের ('.$c('customer_tomorrow_until').') পরে হতে পারে না — গ্রাহক আগে মেনু দেখবেন।';
        }
        if ($s['menu_until'] < $s['cook_tomorrow_from']) {
            $out[] = 'কালকের রান্নার কথার শেষ সময় ('.$c('menu_until').') "কাল খাবার দেবেন?" বদলানো শুরুর ('.$c('cook_tomorrow_from').') পরে হতে হবে।';
        }
        if ($s['menu_publish'] >= $s['ready_lunch_from']) {
            $out[] = 'সকালের পোস্টের সময় ('.$c('menu_publish').') দুপুরের "খাবার তৈরি" শুরুর ('.$c('ready_lunch_from').') আগে হতে হবে।';
        }
        foreach (['decline_minutes' => [1, 120], 'customer_days_ahead' => [1, 60], 'price_ask_minutes' => [5, 240]] as $k => [$min, $max]) {
            if ($s[$k] < $min || $s[$k] > $max) {
                $out[] = self::LABELS[$k].': '.Order::banglaDigits($min).' থেকে '.Order::banglaDigits($max).'-এর মধ্যে দিন।';
            }
        }

        return $out;
    }

    /**
     * Words the chat bot's facts can use, so they always say the times in force:
     * "{{menu_until}}" → "সকাল ১০টা", "{{decline_minutes}}" → "১০".
     *
     * @return array<string, string>
     */
    public static function botTokens(): array
    {
        $out = [];
        foreach (self::all() as $k => $v) {
            $out['{{'.$k.'}}'] = in_array($k, self::TIME_KEYS, true) ? ContactHours::clock((string) $v) : Order::banglaDigits((string) $v);
        }

        return $out;
    }
}
