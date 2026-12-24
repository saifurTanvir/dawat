<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\MealDish;
use App\Services\Money\BoxCost;
use App\Services\Money\DeliveryFees;
use App\Services\Money\MealCalculator;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Owner (24 Dec): the price calculator, open to everyone (dawat.cloud/calculator). A customer builds a plate
 * and sees how its price is made: the market cost of each dish, the cook's work with Dawat's service,
 * the customer's share of the food box and the delivery charge for their area. It uses the team's
 * calculator (admin → খাবারের দাম) and today's market prices, so it changes when they change.
 * Only the general rules — no cook's own price or fee is shown.
 */
class PriceCalculatorController extends Controller
{
    public function __invoke(Request $request, MealCalculator $calc): View
    {
        $dishIds = collect((array) $request->query('d', []))->flatMap(fn ($v) => explode(',', (string) $v))
            ->map(fn ($v) => (int) $v)->filter()->unique()->take(20)->values();
        if (! $request->has('d')) {
            $rice = MealDish::query()->active()->where('section', 'rice')->value('id');
            $dishIds = collect(array_filter([$rice]));
        }
        $areas = Area::active()->where('for_customers', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'delivery_fee_paisa']);
        $area = $areas->firstWhere('id', (int) $request->query('area'));
        $oilId = (int) $request->query('oil') ?: null;

        $quote = $calc->quote(null, $dishIds->all(), $oilId);
        $price = (int) $quote['suggested']['price_paisa'];
        $box = BoxCost::setting();
        $boxCustomer = BoxCost::customerPerPlate();
        $delivery = DeliveryFees::rule($area)['paisa'];

        return view('web.price-calculator', [
            'catalog' => $calc->catalog(null),
            'picked' => $dishIds->all(),
            'oilId' => $quote['oil']['id'] ?? null,
            'areas' => $areas,
            'area' => $area,
            'quote' => $quote,
            'bill' => $quote['lines'] === [] ? null : [
                'cost' => $quote['cost_paisa'],
                'work' => max(0, $price - $quote['cost_paisa']),
                'food' => $price,
                'box' => $boxCustomer,
                'box_full' => $box['paisa'],
                'box_pct' => $box['paisa'] > 0 ? (int) round($boxCustomer * 100 / $box['paisa']) : 0,
                'delivery' => $delivery,
                'total' => $price + $boxCustomer + $delivery,
            ],
            'meta' => [
                'title' => 'খাবারের দাম কত হবে? · দাওয়াত',
                'description' => 'প্লেটে কী কী থাকবে বেছে নিন — বাজারদর ধরে দাম কীভাবে হয়, বক্স আর ডেলিভারিসহ মোট কত, এক নজরে।',
                'url' => url('/calculator'), 'canonical' => url('/calculator'), 'image' => null,
            ],
        ]);
    }
}
