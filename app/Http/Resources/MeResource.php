<?php

namespace App\Http\Resources;

use App\Enums\CustomerStatus;
use App\Models\User;
use App\Services\Admin\Impersonate;
use App\Services\Money\ShahidarPay;
use App\Support\ContactHours;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user's own profile. Only ever returned to that user.
 *
 * @mixin User
 */
class MeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $kitchen = $this->kitchen;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'roles' => $this->getRoleNames()->values(),
            // F51: someone else is using the app as this person.
            'impersonation' => ($imp = Impersonate::current($request->user())) ? [
                'by' => $imp->actorLabel(),
                'ends_at' => $imp->ends_at->toIso8601String(),
            ] : null,
            // F41: when they may be called.
            'contact' => ContactHours::forMe($this->resource),
            // QA re-check: a regular customer opens on today's box and delivery code, not the feed.
            'is_regular' => $this->customer !== null && $this->customer->status !== CustomerStatus::Stopped,
            // F259: an area manager on a monthly salary has no "আমার আয়" tab.
            'am_per_parcel' => $this->hasRole('shahidar') ? ShahidarPay::perParcel($this->resource) : null,
            'kitchen' => $kitchen ? [
                'id' => $kitchen->id,
                'status' => $kitchen->status->value,
                'status_label' => $kitchen->status->label(),
            ] : null,
        ];
    }
}
