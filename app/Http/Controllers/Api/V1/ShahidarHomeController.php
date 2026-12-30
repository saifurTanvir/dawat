<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MealSlot;
use App\Http\Controllers\Controller;
use App\Models\BoxRound;
use App\Models\BoxRoundStop;
use App\Models\BoxSupply;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Delivery\FirstVisitPin;
use App\Services\Exceptions\DayOverride;
use App\Services\Kitchens\CookDay;
use App\Services\Money\CashHandovers;
use App\Services\Money\FixedPlatePrice;
use App\Services\Money\ShahidarPay;
use App\Services\Shahidars\AmDay;
use App\Services\Shahidars\BoxRounds;
use App\Services\Shahidars\BoxStock;
use App\Services\Shahidars\MapSetup;
use App\Support\BnDate;
use App\Support\Geo\GeoPoint;
use Illuminate\Database\Eloquent\Model;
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

    /** F186: POST /api/v1/shahidar/cash/handover — "অপারেশন হেডকে ৳… দিলাম". */
    public function handover(Request $request, CashHandovers $handovers): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $h = $handovers->give($request->user(), $data['note'] ?? null);

        return response()->json(['data' => $this->am->cash($request->user()),
            'message' => BnDate::taka($h->amount_paisa).' দিয়েছেন বলে জানানো হলো — '.$h->to->name.' "বুঝে পেয়েছি" চাপলে আপনার হাত থেকে কমবে।']);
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
            // F257: a fixed-price cook's menu needs no price (also when he sends it for her)
            'price_taka' => [Rule::requiredIf(fn () => ! FixedPlatePrice::applies($kitchen)), 'nullable', 'integer', 'min:1', 'max:1000000'],
            'images' => ['nullable', 'array', 'max:2'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
            'extra_plates' => ['nullable', 'integer', 'min:0', 'max:20'],
        ], [
            'price_taka.required' => 'এক প্লেটের দাম লিখুন।',
            'price_taka.min' => 'এক প্লেটের দাম লিখুন।',
            'images.max' => 'সর্বোচ্চ ২টা ছবি দেওয়া যাবে।',
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $day->sendMenu($kitchen, $slot, $data['text'], (int) ($data['price_taka'] ?? 0) * 100, $request->file('images', []), $request->user(), (int) ($data['extra_plates'] ?? 0));

        return response()->json([
            'data' => AmDay::kitchenDay($kitchen->fresh()),
            'message' => $kitchen->display_name.'-এর কাল '.$slot->of().' খাবার পাঠানো হলো। গ্রাহক আর গৃহিণী দুজনেই দেখবেন।',
        ]);
    }

    /**
     * F176: POST /api/v1/shahidar/kitchens/{kitchen}/override {day, meal_slot, serve, title?, price_taka?, reason}
     * — one of his cooks' today or tomorrow, outside the usual times.
     */
    public function overrideKitchen(Request $request, Kitchen $kitchen, DayOverride $override): JsonResponse
    {
        abort_unless(DayOverride::mayKitchen($request->user(), $kitchen), 404);
        $data = $request->validate([
            'day' => ['required', Rule::in(['today', 'tomorrow'])],
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))],
            'serve' => ['required', 'boolean'],
            'title' => ['nullable', 'required_if:serve,true,1', 'string', 'min:2', 'max:100'],
            'price_taka' => ['nullable', 'required_if:serve,true,1', 'integer', 'min:1', 'max:2000'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ], [
            'title.required_if' => 'কী রান্না হবে লিখুন।',
            'price_taka.required_if' => 'এক প্লেটের দাম লিখুন।',
            'reason.required' => 'কেন বদলাচ্ছেন লিখুন।',
            'reason.min' => 'কেন বদলাচ্ছেন লিখুন।',
        ]);
        $slot = MealSlot::from($data['meal_slot']);
        $serve = (bool) $data['serve'];
        $price = (int) ($data['price_taka'] ?? 0) * 100;
        $me = $request->user();
        match ([$data['day'], $serve]) {
            ['tomorrow', false] => $override->cookTomorrow($kitchen, false, $me, $data['reason']),
            ['tomorrow', true] => $override->cookTomorrowMenu($kitchen, $slot, $data['title'], $price, $me, $data['reason']),
            ['today', false] => $override->cookTodayOff($kitchen, $slot, $me, $data['reason']),
            default => $override->cookToday($kitchen, $slot, $data['title'], $price, $me, $data['reason']),
        };

        return response()->json(['data' => $this->am->people($me), 'message' => $kitchen->display_name.'-এর '.($data['day'] === 'today' ? 'আজকের' : 'কালকের').' খাবার বদলানো হলো। উনি ফোনে জানবেন।']);
    }

    /** F176: POST /api/v1/shahidar/customers/{customer}/override {day, meal_slot, taking, reason} */
    public function overrideCustomer(Request $request, Customer $customer, DayOverride $override): JsonResponse
    {
        abort_unless(DayOverride::mayCustomer($request->user(), $customer), 404);
        $data = $request->validate([
            'day' => ['required', Rule::in(['today', 'tomorrow'])],
            'meal_slot' => ['required', Rule::in(array_map(fn (MealSlot $s) => $s->value, CookDay::SLOTS))],
            'taking' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ], ['reason.required' => 'কেন বদলাচ্ছেন লিখুন।', 'reason.min' => 'কেন বদলাচ্ছেন লিখুন।']);
        $slot = MealSlot::from($data['meal_slot']);
        $data['day'] === 'today'
            ? $override->customerToday($customer, $slot, (bool) $data['taking'], $request->user(), $data['reason'])
            : $override->customerTomorrow($customer, $slot, (bool) $data['taking'], $request->user(), $data['reason']);

        return response()->json(['data' => $this->am->people($request->user()), 'message' => ($customer->user?->name ?: 'গ্রাহক').'-এর খাবার বদলানো হলো। উনি ফোনে জানবেন।']);
    }

    /** GET /api/v1/shahidar/boxes — "বক্সের হিসাব" */
    public function boxes(Request $request, BoxStock $stock): JsonResponse
    {
        return response()->json(['data' => $stock->forShahidar($request->user())]);
    }

    /** POST /api/v1/shahidar/kitchens/{kitchen}/boxes {boxes, note} — "বক্স দিয়ে এসেছি" */
    public function giveBoxes(Request $request, Kitchen $kitchen, BoxStock $stock): JsonResponse
    {
        abort_unless(AmDay::hasKitchen($request->user(), $kitchen), 404);
        $data = $request->validate(['boxes' => ['required', 'integer', 'min:1', 'max:500'], 'note' => ['nullable', 'string', 'max:200']],
            ['boxes.required' => 'কতটা বক্স দিলেন লিখুন।', 'boxes.min' => 'কতটা বক্স দিলেন লিখুন।']);
        $stock->give($kitchen, $request->user(), (int) $data['boxes'], $data['note'] ?? null);

        return response()->json(['data' => $stock->forShahidar($request->user()),
            'message' => $kitchen->display_name.'-কে '.Order::banglaDigits((string) $data['boxes']).'টা বক্স দেওয়া লেখা হলো। ভুল হলে ১০ মিনিটের মধ্যে মুছতে পারবেন।']);
    }

    /** DELETE /api/v1/shahidar/boxes/{supply} — typed wrong */
    public function undoBoxes(Request $request, BoxSupply $supply, BoxStock $stock): JsonResponse
    {
        $stock->undo($supply, $request->user());

        return response()->json(['data' => $stock->forShahidar($request->user()), 'message' => 'মুছে দেওয়া হলো।']);
    }

    /** GET /api/v1/shahidar/box-round/plan?per_cook=10 — who needs how many, and the total to carry */
    public function boxPlan(Request $request, BoxRounds $rounds): JsonResponse
    {
        $data = $request->validate(['per_cook' => ['required', 'integer', 'min:1', 'max:200']]);
        $current = $rounds->current($request->user());

        return response()->json(['data' => $rounds->plan($request->user(), (int) $data['per_cook']) + ['current_id' => $current?->id]]);
    }

    /** POST /api/v1/shahidar/box-round {per_cook, lat?, lng?} */
    public function boxStart(Request $request, BoxRounds $rounds): JsonResponse
    {
        $data = $request->validate([
            'per_cook' => ['required', 'integer', 'min:1', 'max:200'],
            'lat' => ['nullable', 'numeric', 'between:20,27'],
            'lng' => ['nullable', 'numeric', 'between:88,93'],
        ]);
        $round = $rounds->start($request->user(), (int) $data['per_cook'], isset($data['lat']) ? (float) $data['lat'] : null, isset($data['lng']) ? (float) $data['lng'] : null);

        return response()->json(['data' => $rounds->view($round)]);
    }

    /** GET /api/v1/shahidar/box-rounds/{round} */
    public function boxRound(Request $request, BoxRound $round, BoxRounds $rounds): JsonResponse
    {
        abort_unless($round->shahidar_id === $request->user()->id, 404);

        return response()->json(['data' => $rounds->view($round)]);
    }

    /** POST /api/v1/shahidar/box-round/stops/{stop}/give {boxes} */
    public function boxGive(Request $request, BoxRoundStop $stop, BoxRounds $rounds): JsonResponse
    {
        $data = $request->validate(['boxes' => ['required', 'integer', 'min:0', 'max:500']]);
        // F207 (owner, 18 Dec): the box round's first visit to a cook with no map takes it, like a pickup (F206).
        abort_unless($stop->round?->shahidar_id === $request->user()->id, 404);
        if ((int) $data['boxes'] > 0 && ! $stop->done_at) {
            FirstVisitPin::kitchen($request, $stop->kitchen, $request->user());
        }
        $rounds->give($request->user(), $stop, (int) $data['boxes']);

        return response()->json(['data' => $rounds->view($stop->round->fresh()), 'message' => $stop->kitchen->display_name.'-কে '.Order::banglaDigits((string) $data['boxes']).'টা বক্স দেওয়া লেখা হলো।']);
    }

    /** POST /api/v1/shahidar/box-round/stops/{stop}/skip */
    public function boxSkip(Request $request, BoxRoundStop $stop, BoxRounds $rounds): JsonResponse
    {
        $rounds->skip($request->user(), $stop);

        return response()->json(['data' => $rounds->view($stop->round->fresh()), 'message' => $stop->kitchen->display_name.' — এবার বাদ।']);
    }

    /** POST /api/v1/shahidar/box-rounds/{round}/finish */
    public function boxFinish(Request $request, BoxRound $round, BoxRounds $rounds): JsonResponse
    {
        $rounds->finish($request->user(), $round);

        return response()->json(['data' => $rounds->view($round->fresh()), 'message' => 'বক্সের রাউন্ড শেষ।']);
    }

    /** F259: GET /api/v1/shahidar/map-setup?q= — "ম্যাপ সেটআপ": customers and cooks, pin set or not (never where). */
    public function mapSetup(Request $request, MapSetup $map): JsonResponse
    {
        return response()->json(['data' => $map->list($request->user(), $request->string('q')->limit(60)->toString())]);
    }

    /** F259: POST /api/v1/shahidar/map-setup/customers/{customer} {lat, lng, accuracy, confirm} */
    public function mapCustomer(Request $request, Customer $customer, MapSetup $map): JsonResponse
    {
        abort_unless($map->mayCustomer($request->user(), $customer), 404);

        return $this->putPin($request, $map, $customer, 'গ্রাহক '.($customer->user?->name ?: ''));
    }

    /** F259: POST /api/v1/shahidar/map-setup/kitchens/{kitchen} {lat, lng, accuracy, confirm} */
    public function mapKitchen(Request $request, Kitchen $kitchen, MapSetup $map): JsonResponse
    {
        abort_unless($map->mayKitchen($request->user(), $kitchen), 404);

        return $this->putPin($request, $map, $kitchen, 'গৃহিণী '.$kitchen->display_name);
    }

    private function putPin(Request $request, MapSetup $map, Model $place, string $name): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'integer', 'min:0', 'max:'.MapSetup::MAX_ACCURACY_M],
            'confirm' => ['accepted'],
        ], [
            'accuracy.max' => 'লোকেশন ঠিকমতো আসেনি। খোলা জায়গায় বা জানালার কাছে গিয়ে আবার চেষ্টা করুন।',
            'confirm.accepted' => 'আগে নিশ্চিত করুন যে আপনি ঠিক সেই বাসায় আছেন।',
            'lat.required' => 'ফোনের লোকেশন পাওয়া যায়নি।',
        ]);
        $map->set($request->user(), $place, GeoPoint::make((float) $data['lat'], (float) $data['lng']));

        return response()->json(['message' => $name.'-এর ম্যাপ পিন রাখা হলো ✅']);
    }
}
