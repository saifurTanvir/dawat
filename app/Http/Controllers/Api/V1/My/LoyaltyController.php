<?php

namespace App\Http\Controllers\Api\V1\My;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Loyalty\Loyalty;
use App\Support\BnDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner (30 Dec): the customer's points and how far the next 5th-meal discount is. */
class LoyaltyController extends Controller
{
    /** GET /api/v1/my/loyalty */
    public function show(Request $request): JsonResponse
    {
        $uid = $request->user()->id;

        return response()->json(['data' => [
            ...Loyalty::summary($uid),
            'history' => Loyalty::history($uid)->take(30)->map(fn (Order $o) => [
                'id' => $o->id,
                'no' => $o->loyalty_no,
                'date' => BnDate::day($o->service_date),
                'meal' => $o->meal_slot?->label(),
                'title' => $o->title,
                'points' => (int) $o->loyalty_points,
                'discount_paisa' => (int) $o->loyalty_paisa,
                'arrived' => $o->status->value === 'delivered',
            ])->values(),
        ]]);
    }
}
