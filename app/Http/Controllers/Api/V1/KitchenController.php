<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\KitchenStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\UpdateKitchenRequest;
use App\Http\Resources\OwnKitchenResource;
use App\Models\Kitchen;
use App\Models\User;
use App\Services\Kitchens\KitchenPlace;
use App\Services\Meta\MetaEvents;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KitchenController extends Controller
{
    /** GET /api/v1/kitchen — the signed-in cook's own kitchen. */
    public function show(Request $request): OwnKitchenResource|JsonResponse
    {
        $kitchen = $request->user()->kitchen?->load('area');

        if (! $kitchen) {
            return response()->json(['message' => 'আপনি এখনো রাঁধুনি হিসেবে নিবন্ধন করেননি।'], 404);
        }

        return OwnKitchenResource::make($kitchen);
    }

    /**
     * POST /api/v1/kitchen — "I want to cook for Dawat".
     * Creates a pending kitchen; an admin must approve it before any post goes live (F3).
     */
    public function store(Request $request, MetaEvents $meta): JsonResponse
    {
        $user = $request->user();

        if ($user->kitchen) {
            return response()->json(['message' => 'আপনার রান্নাঘর আগেই নিবন্ধিত আছে।'], 409);
        }

        $data = $request->validate(self::cookRules(blank($user->name)), self::cookMessages());
        $kitchen = self::createFor($user, $data);

        return OwnKitchenResource::make($kitchen->load('area'))
            ->additional([
                'message' => 'নিবন্ধন হয়েছে। দাওয়াত টিম যাচাই করে অনুমোদন দিলে পোস্ট করতে পারবেন।',
                // F54: a new cook is the result the cook ads are paid for.
                'meta_event' => $meta->record('CompleteRegistration', 'cook-'.$kitchen->id, $request, $user, custom: ['content_name' => 'cook']),
            ])
            ->response()
            ->setStatusCode(201);
    }

    /** @return array<string, mixed> What a cook gives when she joins (signed in, or F168's application without a code). */
    public static function cookRules(bool $needName): array
    {
        return [
            'display_name' => ['required', 'string', 'min:2', 'max:60'],
            // Her own name: how the team addresses her on the phone (asked when the account has none).
            'name' => [$needName ? 'required' : 'nullable', 'string', 'min:2', 'max:60'],
            // F151 (owner, 5 Dec): address and home pin at sign-up; her area comes from the pin.
            'pickup_address' => ['required', 'string', 'min:5', 'max:255'],
            ...KitchenSettingsController::pinRules(),
        ];
    }

    /** @return array<string, string> */
    public static function cookMessages(): array
    {
        return [
            ...KitchenSettingsController::pinMessages(),
            'pickup_address.required' => 'বাসার ঠিকানা লিখুন — এলাকা ম্যানেজার এখান থেকে খাবার নেবেন।',
            'pickup_address.min' => 'ঠিকানা একটু খুলে লিখুন — বাড়ি, রোড, এলাকা।',
            'name.required' => 'আপনার নিজের নাম লিখুন — দাওয়াত টিম ফোনে এই নামে ডাকবে।',
            'display_name.required' => 'রান্নাঘরের একটা নাম দিন, যেমন "রহিমা খালার রান্নাঘর"।',
            'display_name.min' => 'নাম কমপক্ষে ২ অক্ষরের হতে হবে।',
            'display_name.max' => 'নাম ৬০ অক্ষরের মধ্যে রাখুন।',
        ];
    }

    /** A pending kitchen for $user, at her pin. */
    public static function createFor(User $user, array $data): Kitchen
    {
        if (filled($data['name'] ?? null)) {
            $user->forceFill(['name' => trim($data['name'])])->save();
        }

        return DB::transaction(function () use ($user, $data) {
            $kitchen = Kitchen::create([
                'user_id' => $user->id,
                'display_name' => $data['display_name'],
                'pickup_address' => trim($data['pickup_address']),
                'status' => KitchenStatus::Pending,
            ]);
            app(KitchenPlace::class)->moveTo($kitchen, GeoPoint::make($data['lat'], $data['lng']));
            $user->assignRole(Roles::COOK);
            $user->setRelation('kitchen', $kitchen);

            return $kitchen;
        });
    }

    /**
     * PATCH /api/v1/kitchen — one-time setup and later changes (F4, F5).
     * The exact home location is stored but never returned.
     */
    public function update(UpdateKitchenRequest $request): OwnKitchenResource
    {
        $kitchen = $request->user()->kitchen;
        $data = $request->validated();

        if (isset($data['lat'], $data['lng'])) {
            $kitchen->location = GeoPoint::make($data['lat'], $data['lng']);
        }
        unset($data['lat'], $data['lng']);

        $kitchen->fill($data)->save();

        return OwnKitchenResource::make($kitchen->fresh()->load('area'));
    }
}
