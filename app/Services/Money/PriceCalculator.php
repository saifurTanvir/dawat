<?php

namespace App\Services\Money;

use App\Models\AppSetting;

/**
 * F116: the price calculator in the admin panel — a sandbox for trying fee
 * plans before charging anyone. Nothing here touches real boxes; CookFees and
 * the area delivery fee are still what the app charges.
 *
 * For a cook's price per plate, each plan says what comes off her price and
 * what is added to the customer's price. Out of that the rider is paid, then
 * each cost item (VAT, gateway, risk fund, anything new) comes off Dawat's
 * share in order. What is left is Dawat's net per plate; monthly costs give
 * how many plates a day it takes to break even.
 *
 * Stored like CookFees: fixed amounts in paisa, percents in hundredths of a
 * percent (1500 = 15%).
 */
class PriceCalculator
{
    public const KEY = 'price_calculator';

    public const TYPES = ['fixed' => 'প্রতি প্লেট টাকা (৳)', 'percent' => 'শতকরা (%)'];

    /** What a cost item's percent is taken of. */
    public const BASES = [
        'dawat' => 'দাওয়াতের আয় (রাইডারের পরে)',
        'left' => 'এ পর্যন্ত যা বাকি থাকে',
        'customer' => 'কাস্টমারের মোট দাম',
        'food' => 'গৃহিণীর দাম',
    ];

    public const ROUNDING = [0 => 'রাউন্ড নয়', 500 => '৫ টাকার ঘরে', 1000 => '১০ টাকার ঘরে'];

    public static function defaults(): array
    {
        $fixed = fn (int $taka) => ['type' => 'fixed', 'value' => $taka * 100];

        return [
            'prices' => [8000, 10000, 10500, 11000, 12000],
            'rider' => $fixed(25),
            // F121: the owner's final plan first; the others for comparing.
            'plans' => [
                ['name' => 'চূড়ান্ত: গৃহিণী ১৫, কাস্টমার ২৫', 'cook' => $fixed(15), 'customer' => $fixed(25), 'round_to' => 0],
                ['name' => '% মডেল: গৃহিণী ১০%, কাস্টমার +৩০', 'cook' => ['type' => 'percent', 'value' => 1000], 'customer' => $fixed(30), 'round_to' => 1000],
                ['name' => 'ফ্ল্যাট: গৃহিণী ১৫, কাস্টমার ১৫', 'cook' => $fixed(15), 'customer' => $fixed(15), 'round_to' => 0],
                ['name' => 'ফ্ল্যাট: গৃহিণী ১৫, কাস্টমার ২০', 'cook' => $fixed(15), 'customer' => $fixed(20), 'round_to' => 0],
            ],
            'items' => [
                ['name' => 'VAT', 'type' => 'percent', 'value' => 1500, 'base' => 'dawat', 'inclusive' => true],
                ['name' => 'bKash / গেটওয়ে', 'type' => 'percent', 'value' => 150, 'base' => 'customer', 'inclusive' => false],
                ['name' => 'স্টিকার', 'type' => 'fixed', 'value' => 6, 'base' => 'dawat', 'inclusive' => false],
                ['name' => 'রিস্ক ফান্ড', 'type' => 'percent', 'value' => 1000, 'base' => 'left', 'inclusive' => false],
            ],
            // Running costs only (owner, 30 Nov); salary, server, licence, bags and boxes are investment.
            'monthly' => [
                ['name' => 'AI', 'amount' => 280000],
                ['name' => 'বিজ্ঞাপন (দিনে ৳১৫০ + ১৫% VAT)', 'amount' => 517500],
                ['name' => 'SMS', 'amount' => 50000],
                ['name' => 'মোবাইল', 'amount' => 50000],
            ],
            'days' => 22,
            'plates_per_day' => 50,
        ];
    }

    public function settings(): array
    {
        return AppSetting::get(self::KEY, self::defaults()) ?: self::defaults();
    }

    /** A fixed amount, or a percent of $base. */
    public static function part(array $rule, float $base): float
    {
        $value = (float) ($rule['value'] ?? 0);

        return ($rule['type'] ?? 'fixed') === 'percent' ? $base * $value / 10000 : $value;
    }

    /**
     * Every plan at every test price. Amounts are paisa, kept as floats so a
     * 1.5% gateway on ৳145 is not rounded away; round only when showing.
     */
    public function calculate(array $s): array
    {
        $prices = array_values(array_filter(array_map('intval', $s['prices'] ?? []), fn ($p) => $p > 0));
        $monthly = array_sum(array_map(fn ($m) => (int) ($m['amount'] ?? 0), $s['monthly'] ?? []));
        $days = max(1, (int) ($s['days'] ?? 26));
        $platesPerDay = max(0, (int) ($s['plates_per_day'] ?? 0));

        $plans = [];
        foreach ($s['plans'] ?? [] as $plan) {
            $rows = array_map(fn (int $price) => $this->plate($price, $plan, $s), $prices);
            $avgNet = $rows ? array_sum(array_column($rows, 'net')) / count($rows) : 0.0;
            $plans[] = [
                'name' => (string) ($plan['name'] ?? ''),
                'rows' => $rows,
                'avg_net' => $avgNet,
                // Plates a day for the month's costs, at the average of the test prices.
                'breakeven_per_day' => $avgNet > 0 ? (int) ceil($monthly / $avgNet / $days) : null,
                'monthly_profit' => $avgNet * $platesPerDay * $days - $monthly,
            ];
        }

        return ['plans' => $plans, 'monthly' => $monthly, 'days' => $days, 'plates_per_day' => $platesPerDay];
    }

    public function plate(int $food, array $plan, array $s): array
    {
        $cookCut = min($food, self::part($plan['cook'] ?? [], $food));
        $added = self::part($plan['customer'] ?? [], $food);
        $step = (int) ($plan['round_to'] ?? 0);
        $raw = $food + $added;
        $customer = $step > 0 ? ceil(round($raw, 4) / $step) * $step : $raw;
        $rider = self::part($s['rider'] ?? [], $customer);
        $dawat = $cookCut + ($customer - $food) - $rider;

        $left = $dawat;
        $items = [];
        foreach ($s['items'] ?? [] as $item) {
            $base = match ($item['base'] ?? 'dawat') {
                'customer' => $customer,
                'food' => $food,
                'left' => $left,
                default => $dawat,
            };
            if (($item['type'] ?? 'fixed') === 'percent') {
                $rate = (float) ($item['value'] ?? 0) / 10000;
                // "Inclusive": the base already has it inside, as VAT on a fee that includes VAT.
                $amount = ! empty($item['inclusive']) ? $base * $rate / (1 + $rate) : $base * $rate;
                $amount = max(0.0, $amount);
            } else {
                $amount = (float) ($item['value'] ?? 0);
            }
            $items[] = ['name' => (string) ($item['name'] ?? ''), 'amount' => $amount];
            $left -= $amount;
        }

        return [
            'food' => $food,
            'cook_cut' => $cookCut,
            'cook_gets' => $food - $cookCut,
            'added' => $added,
            'rounding' => $customer - $raw,
            'customer' => $customer,
            'markup' => $food > 0 ? ($customer - $food) / $food : 0.0,
            'rider' => $rider,
            'dawat' => $dawat,
            'items' => $items,
            'net' => $left,
        ];
    }
}
