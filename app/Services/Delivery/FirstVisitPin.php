<?php

namespace App\Services\Delivery;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Geo\GeoPoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * F206 (owner, 18 Dec): the first visit takes the map.
 *
 * Getting cooks to drop their own pin has been a struggle, so the delivery man does it:
 * the first time he picks up from a cook with no pin, or hands over at a home or an office
 * with no pin, the app takes his phone's location there — and without it the pickup or
 * the handover does not go through. Once saved, the place is never asked for again.
 *
 * The app sends pin_lat, pin_lng, pin_accuracy (metres); a reading worse than
 * MAX_ACCURACY_M is refused so a wrong pin is not saved.
 */
final class FirstVisitPin
{
    public const MAX_ACCURACY_M = 100;

    public static function kitchen(Request $request, Kitchen $kitchen, User $by): void
    {
        self::take($request, $kitchen, 'kitchen', 'গৃহিণী '.$kitchen->display_name, $by);
    }

    /** A regular customer's home; one-off buyers have no record to keep a pin on. */
    public static function customer(Request $request, ?Customer $customer, User $by): void
    {
        if ($customer) {
            self::take($request, $customer, 'customer', 'গ্রাহক '.($customer->user?->name ?: ''), $by);
        }
    }

    public static function office(Request $request, ?Company $company, User $by): void
    {
        if ($company) {
            self::take($request, $company, 'office', 'অফিস '.$company->name, $by);
        }
    }

    private static function take(Request $request, Model $place, string $for, string $name, User $by): void
    {
        if (! config('dawat.first_visit_pin', true) || $place->location !== null) {
            return;
        }
        $lat = $request->input('pin_lat');
        $lng = $request->input('pin_lng');
        $accuracy = (int) $request->input('pin_accuracy', 9999);

        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            self::ask($for, $name, "প্রথমবার এসেছেন — {$name}-এর ম্যাপ এখনো নেই। ঠিক জায়গায় (গেটের সামনে) দাঁড়িয়ে লোকেশন নিন, তারপরই হবে।");
        }
        if ($accuracy > self::MAX_ACCURACY_M) {
            self::ask($for, $name, "লোকেশন ঠিকমতো আসেনি (±{$accuracy} মিটার)। খোলা জায়গায় বা জানালার কাছে দাঁড়িয়ে আবার নিন।");
        }

        $place->forceFill([
            'location' => GeoPoint::make($lat, $lng),
            'location_set_by' => $by->id,
            'location_set_at' => now(),
        ])->save();
    }

    private static function ask(string $for, string $name, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'pin_needed' => ['for' => $for, 'name' => $name],
        ], 422));
    }
}
