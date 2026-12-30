<?php

namespace App\Http\Controllers\Api\V1\My;

use App\Enums\MealSlot;
use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Kitchens\CookDay;
use App\Services\Money\CookLedger;
use App\Services\Money\FixedPlatePrice;
use App\Services\Money\Offers;
use App\Support\BnDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The simple cook journey's three pages: আজকের কাজ, টাকার হিসাব, পাওয়া টাকা. */
class CookDayController extends Controller
{
    public function __construct(private readonly CookDay $day, private readonly CookLedger $ledger) {}

    /** GET /api/v1/my/day */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->day->page($this->kitchen($request))]);
    }

    /** PUT /api/v1/my/day/tomorrow {serving} */
    public function tomorrow(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $data = $request->validate(['serving' => ['required', 'boolean']]);
        $this->day->setTomorrow($kitchen, (bool) $data['serving'], $request->user());

        return response()->json([
            'data' => $this->day->page($kitchen),
            'message' => $data['serving'] ? 'ঠিক আছে, কাল আপনি খাবার দিচ্ছেন।' : 'ঠিক আছে, কাল আপনি খাবার দিচ্ছেন না। রাত ১২টার পর গ্রাহকদের জানানো হবে।',
        ]);
    }

    /** POST /api/v1/my/day/menu {meal_slot, text} */
    public function menu(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $data = $request->validate([
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))],
            'text' => ['required', 'string', 'min:2', 'max:100'],
            'price_taka' => [Rule::requiredIf(fn () => ! FixedPlatePrice::applies($kitchen)), 'nullable', 'integer', 'min:1', 'max:1000000'],
            'images' => ['nullable', 'array', 'max:2'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
            'extra_plates' => ['nullable', 'integer', 'min:0', 'max:20'],
        ], [
            'price_taka.required' => 'এক প্লেটের দাম লিখুন।',
            'price_taka.integer' => 'দাম শুধু টাকার সংখ্যায় লিখুন।',
            'price_taka.min' => 'এক প্লেটের দাম লিখুন।',
            'images.max' => 'সর্বোচ্চ ২টা ছবি দেওয়া যাবে।',
            'images.*.mimes' => 'শুধু JPG, PNG বা WebP ছবি দেওয়া যাবে।',
            'images.*.max' => 'একটা ছবি ১২ MB-এর বেশি হতে পারবে না।',
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $this->day->sendMenu($kitchen, $slot, $data['text'], (int) ($data['price_taka'] ?? 0) * 100, $request->file('images', []), $request->user(), (int) ($data['extra_plates'] ?? 0));

        return response()->json(['data' => $this->day->page($kitchen), 'message' => 'পাঠানো হয়েছে। আপনার গ্রাহক দেখতে পাচ্ছেন কাল '.$slot->of().' কী খাবার।']);
    }

    /** POST /api/v1/my/day/public — owner, 3 Dec: a meal she has no regular customer for, on the feed. */
    public function publicPost(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $data = $request->validate([
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))],
            'text' => ['required', 'string', 'min:2', 'max:100'],
            'price_taka' => [Rule::requiredIf(fn () => ! FixedPlatePrice::applies($kitchen)), 'nullable', 'integer', 'min:1', 'max:1000000'],
            'plates' => ['required', 'integer', 'min:1', 'max:20'],
            'images' => ['nullable', 'array', 'max:2'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
        ], [
            'price_taka.required' => 'এক প্লেটের দাম লিখুন।',
            'plates.required' => 'কত প্লেট দেবেন লিখুন।',
            'plates.min' => 'কত প্লেট দেবেন লিখুন।',
            'images.max' => 'সর্বোচ্চ ২টা ছবি দেওয়া যাবে।',
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $this->day->sendPublic($kitchen, $slot, $data['text'], (int) ($data['price_taka'] ?? 0) * 100, (int) $data['plates'], $request->file('images', []), $request->user());

        return response()->json(['data' => $this->day->page($kitchen->fresh()),
            'message' => 'পোস্ট তৈরি। খাবার তৈরি হলে "খাবার তৈরি" চাপুন — তখন আশেপাশের সবাই দেখবেন।']);
    }

    /** POST /api/v1/my/day/ready {meal_slot} */
    public function ready(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $data = $request->validate(['meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))]]);
        $n = $this->day->ready($kitchen, MealSlot::from($data['meal_slot']));

        return response()->json(['data' => $this->day->page($kitchen), 'message' => $n
            ? 'এলাকা ম্যানেজারকে জানানো হয়েছে খাবার তৈরি ('.Order::banglaDigits((string) $n).'টা বক্স)। উনি এসে নিয়ে যাবেন।'
            : 'আশেপাশের ক্রেতারা এখন আপনার খাবার দেখছেন।']);
    }

    /** GET /api/v1/my/money */
    public function money(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);

        return response()->json(['data' => ['due' => $this->ledger->due($kitchen), 'paid' => $this->ledger->paid($kitchen), 'offers' => Offers::cookBanners($kitchen),
            // F219: her money day — the per-box "পেয়েছি" only shows that day
            'pay' => ['today' => $kitchen->paidOn(now('Asia/Dhaka')), 'label' => $kitchen->payLabel(), 'next' => BnDate::day($kitchen->nextPayDay()).' ('.Kitchen::WEEKDAYS[$kitchen->nextPayDay()->dayOfWeek].')'],
        ]]); // F217
    }

    /** POST /api/v1/my/money/{order}/received */
    public function received(Request $request, Order $order): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $this->ledger->receive($kitchen, $order, $request->user());

        return response()->json(['data' => ['due' => $this->ledger->due($kitchen), 'paid' => $this->ledger->paid($kitchen)], 'message' => 'লেখা হলো: টাকা বুঝে পেয়েছেন। ভুল হলে ১০ মিনিটের মধ্যে "পাওয়া টাকা"-তে গিয়ে ফেরাতে পারবেন।']);
    }

    /** POST /api/v1/my/money/received-all: every line on "টাকার হিসাব" at once. */
    public function receivedAll(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $n = $this->ledger->receiveAll($kitchen, $request->user());

        return response()->json(['data' => ['due' => $this->ledger->due($kitchen), 'paid' => $this->ledger->paid($kitchen)],
            'message' => 'লেখা হলো: '.Order::banglaDigits((string) $n).'টা বক্সের টাকা বুঝে পেয়েছেন। ভুল হলে ১০ মিনিটের মধ্যে "পাওয়া টাকা"-তে গিয়ে ফেরাতে পারবেন।']);
    }

    /** POST /api/v1/my/money/{order}/undo */
    public function undo(Request $request, Order $order): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $this->ledger->undo($kitchen, $order, $request->user());

        return response()->json(['data' => ['due' => $this->ledger->due($kitchen), 'paid' => $this->ledger->paid($kitchen)], 'message' => 'ফেরানো হলো — আবার "টাকার হিসাব"-এ আছে।']);
    }

    private function kitchen(Request $request): Kitchen
    {
        return $request->user()->kitchen ?? abort(404, 'আপনি এখনো রাঁধুনি হিসেবে নিবন্ধন করেননি।');
    }
}
