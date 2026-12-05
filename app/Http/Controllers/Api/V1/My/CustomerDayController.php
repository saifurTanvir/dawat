<?php

namespace App\Http\Controllers\Api\V1\My;

use App\Enums\MealSlot;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Money\CustomerLedger;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\CustomerDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The simple customer journey's four pages: আজকের খাবার, টাকার হিসাব, দেওয়া টাকা, সেটিংস. */
class CustomerDayController extends Controller
{
    public function __construct(private readonly CustomerDay $day, private readonly CustomerLedger $ledger) {}

    /** GET /api/v1/my/meals */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->day->page($this->customer($request))]);
    }

    /** PUT /api/v1/my/meals/tomorrow {meal_slot, taking} */
    public function tomorrow(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, MealSlot::cases()))],
            'taking' => ['required', 'boolean'],
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $this->day->setTomorrow($customer, $slot, (bool) $data['taking']);

        return response()->json([
            'data' => $this->day->page($customer),
            'message' => $data['taking'] ? 'ঠিক আছে, কাল '.$slot->of().' খাবার আসবে।' : 'ঠিক আছে, কাল '.$slot->of().' খাবার আসবে না।',
        ]);
    }

    /** POST /api/v1/my/meals/orders/{order}/accept — F30: today's price is above their limit. */
    public function accept(Request $request, Order $order, BookingPlanner $planner): JsonResponse
    {
        $customer = $this->customer($request);
        abort_unless($order->customer_id === $customer->id, 404);
        $planner->accept($order);

        return response()->json(['data' => $this->day->page($customer), 'message' => 'ঠিক আছে, আজকের খাবার আসবে।']);
    }

    /** GET /api/v1/my/meals/settings */
    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->day->settings($this->customer($request))]);
    }

    /** PUT /api/v1/my/meals/settings {weekdays[], food_avoid, food_prefs} */
    public function saveSettings(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'weekdays' => ['present', 'array', 'max:7'],
            'weekdays.*' => ['distinct', 'integer', 'between:0,6'],
            'food_avoid' => ['nullable', 'string', 'max:300'],
            'food_prefs' => ['nullable', 'string', 'max:300'],
        ], [
            'food_avoid.max' => '৩০০ অক্ষরের মধ্যে লিখুন।',
            'food_prefs.max' => '৩০০ অক্ষরের মধ্যে লিখুন।',
        ]);
        $this->day->saveSettings($customer, $data['weekdays'], $data['food_avoid'] ?? null, $data['food_prefs'] ?? null);

        return response()->json([
            'data' => $this->day->settings($customer->fresh()),
            'message' => $data['weekdays'] === [] ? 'রাখা হয়েছে। কোনো বার বাছাই নেই, তাই কাল থেকে খাবার আসবে না।' : 'রাখা হয়েছে। বারের বদল কাল থেকে চালু হবে।',
        ]);
    }

    /** PUT /api/v1/my/meals/days/{date} {off} — a whole day off, from tomorrow. */
    public function day(Request $request, string $date): JsonResponse
    {
        $customer = $this->customer($request);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);
        $data = $request->validate(['off' => ['required', 'boolean']]);
        $this->day->setDayOff($customer, $date, (bool) $data['off'], $request->user());

        return response()->json([
            'data' => $this->day->settings($customer->fresh()),
            'message' => $data['off'] ? 'ঠিক আছে, ওই দিন দুই বেলার কোনো খাবার আসবে না।' : 'ঠিক আছে, ওই দিন খাবার আসবে।',
        ]);
    }

    /** GET /api/v1/my/meals/money */
    public function money(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->money_($this->customer($request))]);
    }

    /** POST /api/v1/my/meals/money/{order}/paid */
    public function paid(Request $request, Order $order): JsonResponse
    {
        $customer = $this->customer($request);
        $this->ledger->confirm($customer, $order);

        return response()->json(['data' => $this->money_($customer), 'message' => 'লেখা হলো: টাকা দিয়েছেন। ভুল হলে ১০ মিনিটের মধ্যে "দেওয়া টাকা"-তে গিয়ে ফেরাতে পারবেন।']);
    }

    /** POST /api/v1/my/meals/money/paid-all */
    public function paidAll(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $n = $this->ledger->confirmAll($customer);

        return response()->json(['data' => $this->money_($customer), 'message' => 'লেখা হলো: '.Order::banglaDigits((string) $n).'টা খাবারের টাকা দিয়েছেন। ভুল হলে ১০ মিনিটের মধ্যে "দেওয়া টাকা"-তে গিয়ে ফেরাতে পারবেন।']);
    }

    /** POST /api/v1/my/meals/money/{order}/undo */
    public function undo(Request $request, Order $order): JsonResponse
    {
        $customer = $this->customer($request);
        $this->ledger->undo($customer, $order);

        return response()->json(['data' => $this->money_($customer), 'message' => 'ফেরানো হলো — আবার "টাকার হিসাব"-এ আছে।']);
    }

    private function money_(Customer $customer): array
    {
        return ['due' => $this->ledger->due($customer), 'paid' => $this->ledger->paid($customer)];
    }

    private function customer(Request $request): Customer
    {
        return Customer::where('user_id', $request->user()->id)->first() ?? abort(404, 'আপনি এখনো নিয়মিত গ্রাহক হননি।');
    }
}
