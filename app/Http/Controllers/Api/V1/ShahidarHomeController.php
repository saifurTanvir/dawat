<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MealSlot;
use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Services\Kitchens\CookDay;
use App\Services\Money\ShahidarPay;
use App\Services\Shahidars\AmDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Simple area-manager journey: হাতের টাকা, আমার আয়, আমার মানুষ, and sending a cook's menu for her. */
class ShahidarHomeController extends Controller
{
    public function __construct(private readonly AmDay $am) {}

    /** GET /api/v1/shahidar/cash */
    public function cash(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->am->cash($request->user())]);
    }

    /** GET /api/v1/shahidar/income */
    public function income(Request $request, ShahidarPay $pay): JsonResponse
    {
        return response()->json(['data' => $pay->income($request->user())]);
    }

    /** GET /api/v1/shahidar/people */
    public function people(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->am->people($request->user())]);
    }

    /** GET /api/v1/shahidar/kitchens/{kitchen}/day — her "আজকের কাজ", to send her menu for her. */
    public function kitchenDay(Request $request, Kitchen $kitchen): JsonResponse
    {
        abort_unless(AmDay::hasKitchen($request->user(), $kitchen), 404);

        return response()->json(['data' => AmDay::kitchenDay($kitchen)]);
    }

    /** POST /api/v1/shahidar/kitchens/{kitchen}/menu — the same as her own "পাঠান", for her. */
    public function menu(Request $request, Kitchen $kitchen, CookDay $day): JsonResponse
    {
        abort_unless(AmDay::hasKitchen($request->user(), $kitchen), 404);
        $data = $request->validate([
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))],
            'text' => ['required', 'string', 'min:2', 'max:100'],
            'price_taka' => ['required', 'integer', 'min:1', 'max:1000000'],
            'images' => ['nullable', 'array', 'max:2'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
        ], [
            'price_taka.required' => 'এক প্লেটের দাম লিখুন।',
            'price_taka.min' => 'এক প্লেটের দাম লিখুন।',
            'images.max' => 'সর্বোচ্চ ২টা ছবি দেওয়া যাবে।',
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $day->sendMenu($kitchen, $slot, $data['text'], (int) $data['price_taka'] * 100, $request->file('images', []), $request->user());

        return response()->json([
            'data' => AmDay::kitchenDay($kitchen->fresh()),
            'message' => $kitchen->display_name.'-এর আজ '.$slot->of().' খাবার পাঠানো হলো। গ্রাহক আর গৃহিণী দুজনেই জানবেন।',
        ]);
    }
}
