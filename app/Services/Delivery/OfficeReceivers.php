<?php

namespace App\Services\Delivery;

use App\Enums\OrderStatus;
use App\Jobs\SendOfficeDropCode;
use App\Models\Company;
use App\Models\Customer;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\RoundStop;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F182 (owner, 11 Dec): who takes an office's trip, agreed on the phone by the area manager
 * or the team — and which delivery man carries a trip.
 */
class OfficeReceivers
{
    public function __construct(private readonly OfficeTrips $trips) {}

    /** The area manager of one of its boxes, an area manager of its office's area, or an admin. */
    public static function may(User $by, OfficeDrop $drop): bool
    {
        return $by->hasRole(Roles::ADMIN)
            || $drop->orders()->where('shahidar_id', $by->id)->exists()
            || ($by->isShahidar() && $drop->company && $by->shahidarAreas()->whereKey($drop->company->area_id)->exists());
    }

    /**
     * How the office takes its trips, and this trip's receiver.
     *
     * @param  array{mode: string, customer_id?: ?int, name?: ?string, phone?: ?string}  $data
     */
    public function set(OfficeDrop $drop, array $data): void
    {
        $company = $drop->company;
        $mode = $data['mode'];
        if (! array_key_exists($mode, Company::RECEIVE_MODES)) {
            throw ValidationException::withMessages(['mode' => 'কীভাবে নেবেন বাছুন।']);
        }
        DB::transaction(function () use ($drop, $company, $mode, $data) {
            $fields = ['receive_mode' => $mode];
            if (! in_array($mode, ['team_discount', 'team_free'], true)) {
                $phone = filled($data['phone'] ?? null) ? PhoneNumber::normalize((string) $data['phone']) : null;
                if (filled($data['phone'] ?? null) && ! $phone) {
                    throw ValidationException::withMessages(['phone' => 'ফোন নম্বর ঠিক নেই।']);
                }
                $fields += ['receiver_name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : $company->receiver_name, 'receiver_phone' => $phone ?? $company->receiver_phone];
            }
            $company->forceFill($fields)->save();

            $receiver = null;
            if ($company->receivesByTeam() && ! empty($data['customer_id'])) {
                $receiver = Customer::where('company_id', $company->id)->find($data['customer_id']);
                if (! $receiver || ! $drop->orders()->where('customer_id', $receiver->id)->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->exists()) {
                    throw ValidationException::withMessages(['customer_id' => 'এই ট্রিপে ওনার বক্স নেই।']);
                }
                $receiver->forceFill(['is_receiver' => true])->save();
            }
            $changed = $drop->receiver_customer_id !== $receiver?->id;
            $drop->forceFill(['receiver_customer_id' => $receiver?->id])->save();
            $this->trips->stampEstimate($drop->fresh('company'));
            if (($changed || ! $company->receivesByTeam()) && $drop->code) {
                SendOfficeDropCode::dispatch($drop->id, $drop->code)->afterCommit();
            }
        });
    }

    /** Hands a trip not yet on its way to another delivery man of the office's area. */
    public function rider(OfficeDrop $drop, User $rider): int
    {
        if (OfficeTrips::moving($drop)) {
            throw ValidationException::withMessages(['shahidar_id' => 'এই ট্রিপ রওনা হয়ে গেছে, এখন বদলানো যাবে না।']);
        }
        if (! $rider->isShahidar() || ! $rider->shahidarAreas()->whereKey($drop->company?->area_id)->exists()) {
            throw ValidationException::withMessages(['shahidar_id' => 'উনি এই এলাকার ডেলিভারি ম্যান নন।']);
        }

        return DB::transaction(function () use ($drop, $rider) {
            RoundStop::where('office_drop_id', $drop->id)->whereNull('started_at')->delete();

            return Order::where('office_drop_id', $drop->id)->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])
                ->update(['shahidar_id' => $rider->id]);
        });
    }

    /** Delivery men of the office's area, for the "অন্য রাইডার" list. @return list<array{id: int, name: string}> */
    public static function riders(OfficeDrop $drop): array
    {
        return User::role(Roles::SHAHIDAR)->whereHas('shahidarAreas', fn ($q) => $q->whereKey($drop->company?->area_id))
            ->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all();
    }
}
