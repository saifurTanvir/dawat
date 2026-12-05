<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\KitchenPhone;
use App\Models\Order;
use App\Models\PinLink;
use App\Services\Admin\DashboardData;
use App\Services\Kitchens\KitchenPlace;
use App\Support\Geo\Bangladesh;
use App\Support\Geo\GeoPoint;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * F151 (owner, 5 Dec): the cook's own "সেটিংস" — her address, her home pin (her area
 * follows it) and more numbers. Coordinates are taken, never sent back.
 */
class KitchenSettingsController extends Controller
{
    private function kitchen(Request $request): Kitchen
    {
        return $request->user()->kitchen ?? abort(404, 'আপনি এখনো রাঁধুনি হিসেবে নিবন্ধন করেননি।');
    }

    /** GET /api/v1/kitchen/settings */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->kitchen($request))]);
    }

    /** PUT /api/v1/kitchen/settings/address */
    public function address(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['pickup_address' => ['required', 'string', 'min:5', 'max:255']],
            ['pickup_address.required' => 'বাসার ঠিকানা লিখুন।', 'pickup_address.min' => 'ঠিকানা একটু খুলে লিখুন — বাড়ি, রোড, এলাকা।', 'pickup_address.max' => 'ঠিকানা ২৫৫ অক্ষরের মধ্যে রাখুন।'],
        );
        $kitchen = $this->kitchen($request);
        $kitchen->forceFill(['pickup_address' => trim($data['pickup_address'])])->save();

        return response()->json(['message' => 'ঠিকানা রাখা হয়েছে।', 'data' => $this->payload($kitchen)]);
    }

    /** PUT /api/v1/kitchen/settings/location */
    public function location(Request $request, KitchenPlace $place): JsonResponse
    {
        $data = $request->validate(self::pinRules(), self::pinMessages());
        $kitchen = $this->kitchen($request);
        $result = $place->moveTo($kitchen, GeoPoint::make($data['lat'], $data['lng']));
        $kitchen->refresh();

        return response()->json([
            'message' => $result === 'review'
                ? 'লোকেশন পেয়েছি। এটা আপনার আগের এলাকা থেকে অনেক দূরে, তাই দাওয়াত টিম একবার দেখে চালু করবে।'
                : 'লোকেশন রাখা হয়েছে। আপনার এলাকা: '.($kitchen->area?->name ?? '—'),
            'status' => $result,
            'data' => $this->payload($kitchen),
        ]);
    }

    /** POST /api/v1/kitchen/phones */
    public function addPhone(Request $request): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:60'],
            'whatsapp' => ['boolean'],
            'calls' => ['boolean'],
        ], ['phone.required' => 'নম্বরটা লিখুন।', 'note.max' => 'কার নম্বর — ৬০ অক্ষরের মধ্যে লিখুন।']);

        $phone = PhoneNumber::normalize($data['phone']);
        $fail = fn (string $m) => throw ValidationException::withMessages(['phone' => $m]);
        if (! $phone) {
            $fail('নম্বরটা ঠিক নেই। ০১ দিয়ে শুরু ১১ সংখ্যার নম্বর লিখুন।');
        }
        if ($phone === $kitchen->user->phone) {
            $fail('এটা আপনার মূল নম্বর, আগেই আছে।');
        }
        if ($kitchen->phones()->where('phone', $phone)->exists()) {
            $fail('এই নম্বর আগেই যোগ করা আছে।');
        }
        if ($kitchen->phones()->count() >= KitchenPhone::MAX) {
            $fail('সর্বোচ্চ '.Order::banglaDigits(KitchenPhone::MAX).'টা নম্বর যোগ করা যায়। আগে একটা মুছুন।');
        }
        $whatsapp = (bool) ($data['whatsapp'] ?? false);
        $calls = (bool) ($data['calls'] ?? ! $whatsapp);
        if (! $whatsapp && ! $calls) {
            throw ValidationException::withMessages(['calls' => 'এই নম্বরে WhatsApp, কল — অন্তত একটা বেছে নিন।']);
        }

        $kitchen->phones()->create(['phone' => $phone, 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null, 'whatsapp' => $whatsapp, 'calls' => $calls]);

        return response()->json(['message' => 'নম্বর যোগ হয়েছে।', 'data' => $this->payload($kitchen)], 201);
    }

    /** DELETE /api/v1/kitchen/phones/{phone} */
    public function removePhone(Request $request, int $phone): JsonResponse
    {
        $kitchen = $this->kitchen($request);
        $kitchen->phones()->whereKey($phone)->firstOrFail()->delete();

        return response()->json(['message' => 'নম্বর মুছে ফেলা হয়েছে।', 'data' => $this->payload($kitchen)]);
    }

    /** @return array<string, list<string>> */
    public static function pinRules(): array
    {
        return [
            'lat' => ['required', 'numeric', 'between:'.Bangladesh::MIN_LAT.','.Bangladesh::MAX_LAT],
            'lng' => ['required', 'numeric', 'between:'.Bangladesh::MIN_LNG.','.Bangladesh::MAX_LNG],
        ];
    }

    /** @return array<string, string> */
    public static function pinMessages(): array
    {
        return [
            'lat.required' => 'ম্যাপে বাসার জায়গায় পিন দিন।', 'lng.required' => 'ম্যাপে বাসার জায়গায় পিন দিন।',
            'lat.between' => 'লোকেশনটি বাংলাদেশের ভেতরে নয়। ম্যাপে আবার পিন দিন।', 'lng.between' => 'লোকেশনটি বাংলাদেশের ভেতরে নয়। ম্যাপে আবার পিন দিন।',
        ];
    }

    /** Never the coordinates: only whether she has a pin, and her area and zone. */
    private function payload(Kitchen $kitchen): array
    {
        $kitchen->loadMissing(['area', 'user']);
        $zone = $kitchen->area_id !== null ? (app(DashboardData::class)->zoneOfArea()[$kitchen->area_id] ?? null) : null;

        return [
            'main_phone' => $kitchen->user?->phone,
            'pickup_address' => $kitchen->pickup_address,
            'has_location' => $kitchen->location !== null,
            'pin_waiting' => PinLink::query()->needsReview()->where('kitchen_id', $kitchen->id)->exists(),
            'area' => $kitchen->area?->name,
            'zone' => $zone !== null ? DashboardData::zones()[$zone] : null,
            'phones' => $kitchen->phones()->get()->map(fn (KitchenPhone $p) => ['id' => $p->id, 'phone' => $p->phone, 'note' => $p->note, 'whatsapp' => $p->whatsapp, 'calls' => $p->calls])->all(),
            'max_phones' => KitchenPhone::MAX,
        ];
    }
}
