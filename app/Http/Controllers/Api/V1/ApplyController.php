<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\EnsurePerson;
use App\Enums\CustomerStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Regular\SaveRegularRequest;
use App\Models\Customer;
use App\Models\User;
use App\Services\Meta\MetaEvents;
use App\Support\PhoneNumber;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * F168 (owner, 8 Dec): people drop off when asked for an SMS code before they have applied.
 * A cook or a regular customer now applies with just their number — no code — and the team
 * checks the number when they call to onboard. Nothing here signs anyone in: using the app
 * later still needs the SMS code. An existing cook or customer on the number is left alone.
 */
class ApplyController extends Controller
{
    private const PHONE_MESSAGES = [
        'phone.required' => 'মোবাইল নম্বর লিখুন — দাওয়াত টিম এই নম্বরে ফোন করবে।',
        'phone.regex' => 'নম্বরটা ঠিক নেই। ০১ দিয়ে শুরু ১১ সংখ্যার নম্বর লিখুন।',
    ];

    /** POST /api/v1/apply/cook */
    public function cook(Request $request, MetaEvents $meta): JsonResponse
    {
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone')) ?? $request->input('phone')]);
        $data = $request->validate(
            ['phone' => ['required', 'string', 'regex:'.PhoneNumber::PATTERN], ...KitchenController::cookRules(true)],
            [...self::PHONE_MESSAGES, ...KitchenController::cookMessages()],
        );

        $user = User::firstWhere('phone', $data['phone']);
        if ($user?->kitchen) {
            throw ValidationException::withMessages(['phone' => 'এই নম্বরে আগেই রান্নাঘর নিবন্ধিত আছে। এই নম্বর দিয়ে ঢুকে দেখুন।']);
        }
        $existing = $user !== null && filled($user->name);
        $user = app(EnsurePerson::class)($data['phone'], $data['name'], Roles::BUYER);
        if ($existing) {
            unset($data['name']); // an existing account keeps its name
        }
        $kitchen = KitchenController::createFor($user, $data);

        return response()->json([
            'message' => 'আবেদন পেয়েছি! দাওয়াত টিম শিগগিরই '.$user->phone.' নম্বরে ফোন করে কথা বলবে, তারপর অনুমোদন দেবে।',
            'meta_event' => $meta->record('CompleteRegistration', 'cook-'.$kitchen->id, $request, $user, custom: ['content_name' => 'cook']),
        ], 201);
    }

    /** POST /api/v1/apply/regular */
    public function regular(Request $request, MetaEvents $meta): JsonResponse
    {
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone')) ?? $request->input('phone')]);
        $rules = new SaveRegularRequest;
        $data = Validator::make(
            $request->all(),
            ['phone' => ['required', 'string', 'regex:'.PhoneNumber::PATTERN], ...$rules->rules()],
            [...self::PHONE_MESSAGES, ...$rules->messages()],
        )->validate();

        $user = User::firstWhere('phone', $data['phone']);
        $customer = $user ? Customer::where('user_id', $user->id)->first() : null;
        if ($customer && $customer->status !== CustomerStatus::Stopped) {
            throw ValidationException::withMessages(['phone' => 'এই নম্বরে আগেই নিয়মিত খাবারের নিবন্ধন আছে। এই নম্বর দিয়ে ঢুকে বদলান।']);
        }
        $existingName = $user?->name;
        $user = app(EnsurePerson::class)($data['phone'], $data['name'], Roles::BUYER);
        if (filled($existingName)) {
            $data['name'] = $existingName; // an existing account keeps its name
        }
        $customer = RegularController::persist($user, $customer, $data);

        return response()->json([
            'message' => 'অনুরোধ পেয়েছি! দাওয়াত টিম আপনার এলাকার একজন গৃহিণী আর এলাকা ম্যানেজার ঠিক করে '.$user->phone.' নম্বরে ফোন করবে।',
            'meta_event' => $customer->wasRecentlyCreated
                ? $meta->record('Subscribe', 'regular-'.$customer->id, $request, $user, custom: ['content_name' => 'regular'])
                : null,
        ], 201);
    }
}
