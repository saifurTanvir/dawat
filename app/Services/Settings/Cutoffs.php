<?php

namespace App\Services\Settings;

use App\Models\AppSetting;
use App\Models\BotFact;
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
        'cook_tomorrow_until' => '24:00',
        // Cook: today's menu — a reminder, then the last time to send it (after that it posts itself).
        'menu_reminder' => '09:00',
        'menu_until' => '10:00',
        // Cook: "খাবার তৈরি" window per meal; also the last time for a feed post of that meal.
        'ready_lunch_from' => '10:00',
        'ready_lunch_to' => '14:00',
        'ready_dinner_from' => '17:00',
        'ready_dinner_to' => '21:00',
        // Cook: "দিতে পারছি না" on a feed order, minutes after it came.
        'decline_minutes' => 10,
        // Customer: "কাল খাবার নেবেন?" and a day off for tomorrow, until … today.
        'customer_tomorrow_until' => '24:00',
        // Customer: how many days ahead a whole day off can be set.
        'customer_days_ahead' => 14,
        // Customer: minutes to answer when the price is above their limit (F30).
        'price_ask_minutes' => 45,
    ];

    public const LABELS = [
        'cook_tomorrow_from' => '"কাল খাবার দেবেন?" বদলানো শুরু',
        'cook_tomorrow_until' => '"কাল খাবার দেবেন?" বদলানোর শেষ সময়',
        'menu_reminder' => 'রান্নার কথা পাঠানোর রিমাইন্ডার',
        'menu_until' => 'রান্নার কথা পাঠানোর শেষ সময়',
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
        'cook_tomorrow_from', 'cook_tomorrow_until', 'menu_reminder', 'menu_until',
        'ready_lunch_from', 'ready_lunch_to', 'ready_dinner_from', 'ready_dinner_to', 'customer_tomorrow_until',
    ];

    public const NUMBER_KEYS = ['decline_minutes', 'customer_days_ahead', 'price_ask_minutes'];

    /** @return array<string, string|int> */
    public static function all(): array
    {
        $defaults = self::DEFAULTS;
        $defaults['price_ask_minutes'] = (int) config('dawat.orders.ask_minutes', 45);

        return [...$defaults, ...array_intersect_key(AppSetting::get(self::KEY), $defaults)];
    }

    public static function time(string $key): string
    {
        return (string) self::all()[$key];
    }

    public static function number(string $key): int
    {
        return (int) self::all()[$key];
    }

    /** "সকাল ১০টা", "রাত ১২টা". */
    public static function clock(string $key): string
    {
        return ContactHours::clock(self::time($key));
    }

    /** "সকাল ১০টার", "সকাল ১০:৩০-এর" — for "…-এর মধ্যে". */
    public static function clockOf(string $key): string
    {
        return self::of(self::clock($key));
    }

    /** "রাত ৯টা" → "রাত ৯টার"; "সকাল ১১:৩০" → "সকাল ১১:৩০-এর". */
    public static function of(string $clock): string
    {
        return str_ends_with($clock, 'টা') ? $clock.'র' : $clock.'-এর';
    }

    /** @return array{0: ?string, 1: ?string} "খাবার তৈরি" window for lunch or dinner; nulls for other meals. */
    public static function ready(string $slot): array
    {
        if (! in_array($slot, ['lunch', 'dinner'], true)) {
            return [null, null];
        }

        return [self::time('ready_'.$slot.'_from'), self::time('ready_'.$slot.'_to')];
    }

    /** Has the clock reached this limit today? "24:00" is never reached before midnight. */
    public static function passed(string $key, ?Carbon $at = null): bool
    {
        return ($at ?? now(DhakaTime::TZ))->format('H:i') >= self::time($key);
    }

    /** Is it this minute now? For jobs that run at an admin-set time. */
    public static function isNow(string $key, ?Carbon $at = null): bool
    {
        return ($at ?? now(DhakaTime::TZ))->format('H:i') === self::time($key);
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
        if ($s['menu_until'] > $s['ready_lunch_to']) {
            $out[] = 'রান্নার কথা পাঠানোর শেষ সময় ('.$c('menu_until').') দুপুরের "খাবার তৈরি" শেষের ('.$c('ready_lunch_to').') পরে হতে পারে না।';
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
