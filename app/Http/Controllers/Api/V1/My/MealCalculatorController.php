<?php

namespace App\Http\Controllers\Api\V1\My;

use App\Http\Controllers\Controller;
use App\Services\Money\MealCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** F175: the cook's "দাম হিসাব" tab — build a plate, see cost, a fair price and what she keeps. */
class MealCalculatorController extends Controller
{
    /** GET /api/v1/my/meal-calculator */
    public function index(Request $request, MealCalculator $calc): JsonResponse
    {
        return response()->json(['data' => $calc->catalog($request->user()->kitchen)]);
    }

    /** POST /api/v1/my/meal-calculator/quote */
    public function quote(Request $request, MealCalculator $calc): JsonResponse
    {
        $data = $request->validate([
            'dish_ids' => ['present', 'array', 'max:20'],
            'dish_ids.*' => ['integer'],
            'oil_id' => ['nullable', 'integer'],
            'price_taka' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);

        return response()->json(['data' => $calc->quote(
            $request->user()->kitchen,
            array_map('intval', $data['dish_ids']),
            $data['oil_id'] ?? null,
            isset($data['price_taka']) ? $data['price_taka'] * 100 : null,
        )]);
    }
}
