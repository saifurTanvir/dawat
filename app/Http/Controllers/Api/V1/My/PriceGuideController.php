<?php

namespace App\Http\Controllers\Api\V1\My;

use App\Http\Controllers\Controller;
use App\Models\PriceGuide;
use App\Services\Money\CookFees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** F145: the cooks' price guide, with this cook's own fee rules so the app shows what she would get. */
class PriceGuideController extends Controller
{
    /** GET /api/v1/price-guide */
    public function index(Request $request, CookFees $fees): JsonResponse
    {
        $kitchen = $request->user()->kitchen;

        return response()->json([
            'data' => PriceGuide::query()->active()->get(['id', 'title', 'price_paisa'])
                ->map(fn (PriceGuide $g) => ['id' => $g->id, 'title' => $g->title, 'price_paisa' => $g->price_paisa])
                ->values(),
            'fees' => $fees->forApp($kitchen),
        ]);
    }
}
