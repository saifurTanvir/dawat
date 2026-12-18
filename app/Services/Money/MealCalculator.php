<?php

namespace App\Services\Money;

use App\Models\AppSetting;
use App\Models\Kitchen;
use App\Models\MealDish;
use App\Models\MealIngredient;
use Illuminate\Support\Collection;

/**
 * F175: the meal price calculator. A cook (or the team) builds a plate from
 * dishes and an oil; this says what it costs to cook at today's market prices,
 * a fair price (cost + Dawat's fee + her work), what she gets after the fee,
 * what stays with her, and the one price the customer sees (delivery inside).
 * Every price and dish comes from the panel.
 */
class MealCalculator
{
    public const KEY = 'meal_calculator';

    public function __construct(private CookFees $fees) {}

    /** @return array{profit_paisa: int, gas_paisa: int, round_to: int, oil_id: ?int} */
    public function settings(): array
    {
        $s = AppSetting::get(self::KEY, []);

        return [
            'profit_paisa' => (int) ($s['profit_paisa'] ?? 3000),
            'gas_paisa' => (int) ($s['gas_paisa'] ?? 400),
            'round_to' => max(1, (int) ($s['round_to'] ?? 1000)),
            'oil_id' => isset($s['oil_id']) ? (int) $s['oil_id'] : null,
        ];
    }

    /** @return Collection<int, MealIngredient> */
    public function oils(): Collection
    {
        return MealIngredient::query()->active()->where('kind', 'oil')->get();
    }

    public function defaultOil(): ?MealIngredient
    {
        $oils = $this->oils();

        return $oils->firstWhere('id', $this->settings()['oil_id']) ?? $oils->first();
    }

    /** Everything the app needs to build a plate: sections, groups, dishes with their cost in the default oil. */
    public function catalog(?Kitchen $kitchen): array
    {
        $oil = $this->defaultOil();
        $dishes = MealDish::query()->active()->with('ingredient')->get();
        $settings = $this->settings();

        return [
            'sections' => collect(MealDish::SECTIONS)->map(function (string $label, string $key) use ($dishes, $oil) {
                $inSection = $dishes->where('section', $key);

                return [
                    'key' => $key,
                    'label' => $label,
                    'groups' => $inSection->groupBy(fn (MealDish $d) => (string) $d->group)
                        ->map(fn (Collection $g, string $name) => [
                            'name' => $name === '' ? null : $name,
                            'dishes' => $g->map(fn (MealDish $d) => ['id' => $d->id, 'name' => $d->name, 'cost_paisa' => (int) round($d->costPaisa($oil))])->values(),
                        ])->values(),
                ];
            })->filter(fn (array $s) => $s['groups']->isNotEmpty())->values(),
            'oils' => $this->oils()->map(fn (MealIngredient $o) => ['id' => $o->id, 'name' => $o->name])->values(),
            'oil_id' => $oil?->id,
            'gas_paisa' => $settings['gas_paisa'],
            'profit_paisa' => $settings['profit_paisa'],
            'fees' => $this->fees->forApp($kitchen),
        ];
    }

    /**
     * One plate. $pricePaisa is the cook's own price to try, if she typed one.
     *
     * @param  list<int>  $dishIds
     */
    public function quote(?Kitchen $kitchen, array $dishIds, ?int $oilId = null, ?int $pricePaisa = null, ?int $profitPaisa = null): array
    {
        $settings = $this->settings();
        $oil = $oilId ? $this->oils()->firstWhere('id', $oilId) : null;
        $oil ??= $this->defaultOil();

        $byId = MealDish::query()->active()->with('ingredient')->whereIn('id', array_unique($dishIds))->get()->keyBy('id');
        $lines = collect($dishIds)->map(fn ($id) => $byId->get((int) $id))->filter()->values()
            ->map(fn (MealDish $d) => ['id' => $d->id, 'name' => $d->name, 'section' => $d->section, 'cost_paisa' => $d->costPaisa($oil)]);

        $food = (float) $lines->sum('cost_paisa');
        $cost = $lines->isEmpty() ? 0.0 : $food + $settings['gas_paisa'];
        $profit = $profitPaisa ?? $settings['profit_paisa'];
        $suggested = $lines->isEmpty() ? 0 : $this->fairPrice($kitchen, $cost, $profit, $settings['round_to']);
        // A cook with no area yet sees everyone's charge.
        $delivery = DeliveryFees::rule($kitchen?->area)['paisa'];

        return [
            'oil' => $oil ? ['id' => $oil->id, 'name' => $oil->name] : null,
            'lines' => $lines->map(fn (array $l) => [...$l, 'cost_paisa' => (int) round($l['cost_paisa'])])->all(),
            'gas_paisa' => $lines->isEmpty() ? 0 : $settings['gas_paisa'],
            'cost_paisa' => (int) round($cost),
            'profit_paisa' => $profit,
            'suggested' => $this->priceView($kitchen, $suggested, $cost, $delivery),
            'mine' => $pricePaisa ? $this->priceView($kitchen, $pricePaisa, $cost, $delivery) : null,
        ];
    }

    /** At this price: Dawat's cut, what she gets, what stays after the market, what the customer sees. */
    private function priceView(?Kitchen $kitchen, int $price, float $cost, int $delivery): array
    {
        $b = $this->fees->breakdown($kitchen, $price);

        return [
            'price_paisa' => $price,
            'fee_paisa' => $b['platform'] + $b['delivery'],
            'box_paisa' => $b['box'], // F215: her share of the food box, its own line
            'cook_paisa' => $b['cook'],
            'keep_paisa' => (int) round($b['cook'] - $cost),
            'customer_paisa' => $price > 0 ? $price + $delivery + BoxCost::customerPerPlate() : 0, // F215: the customer's box share inside
        ];
    }

    /** The lowest round price that leaves her the cost plus her work after Dawat's cut (fee may be a percent). */
    private function fairPrice(?Kitchen $kitchen, float $cost, int $profit, int $step): int
    {
        $price = (int) (ceil(($cost + $profit) / $step) * $step);
        for ($i = 0; $i < 200 && $this->fees->breakdown($kitchen, $price)['cook'] < $cost + $profit; $i++) {
            $price += $step;
        }

        return $price;
    }
}
