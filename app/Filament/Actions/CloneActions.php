<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Resources\Shahidars\ShahidarResource;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Geo\GeoPoint;
use App\Support\PhoneNumber;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * F155 (owner, 7 Dec): "copy as new" for a customer, a cook or an area manager. The
 * add-form opens already filled from this person — office, area, address, meals,
 * days, pin … — with the phone left empty; change the name and whatever else differs
 * and submit, and a new person is added. Ten Grameenphone staff = one form, ten times.
 */
final class CloneActions
{
    private const LABEL = 'কপি করে নতুন';

    private const HINT = 'সব তথ্য এই জনের থেকে নেওয়া হয়েছে। নতুন মানুষের মোবাইল নম্বর আর নাম দিন, আর যা আলাদা শুধু সেটা বদলান।';

    public static function customer(): Action
    {
        return self::base('cloneCustomer', 'কপি করে নতুন গ্রাহক')
            ->schema(fn () => self::withNewPhone(CustomerResource::createFields(), function (string $phone): ?string {
                return Customer::whereHas('user', fn ($q) => $q->where('phone', $phone))->exists()
                    ? 'এই নম্বরে আগে থেকেই একজন গ্রাহক আছেন।' : null;
            }))
            ->fillForm(fn (Customer $record) => [
                'name' => $record->user?->name,
                'area_id' => $record->area_id,
                'company_id' => $record->company_id,
                'address' => $record->address,
                'note' => $record->note,
                'meal_slots' => $record->meal_slots,
                'plates' => $record->plates,
                'max_price_taka' => $record->max_price_paisa ? intdiv($record->max_price_paisa, 100) : null,
                'weekdays' => $record->weekdays,
                'billing' => $record->billing,
                'where' => self::pin($record->location),
                'welcome_sms' => true,
            ])
            ->action(function (array $data, $livewire) {
                $customer = CustomerResource::createCustomer($data);
                Notification::make()->title('নতুন গ্রাহক যোগ হয়েছে: '.$customer->user->name)->success()->send();
                $livewire->redirect(CustomerResource::getUrl('view', ['record' => $customer]));
            });
    }

    public static function cook(): Action
    {
        return self::base('cloneCook', 'কপি করে নতুন রাঁধুনি')
            // cookFields() already refuses a phone that has a kitchen.
            ->schema(fn () => QuickAddActions::cookFields())
            ->fillForm(fn (Kitchen $record) => [
                'name' => $record->user?->name,
                'display_name' => $record->display_name,
                'pickup_address' => $record->pickup_address,
                'where' => self::pin($record->location),
                'area_id' => $record->area_id,
                'approve' => false,
            ])
            ->action(function (array $data, $livewire) {
                $kitchen = QuickAddActions::createCook($data);
                Notification::make()
                    ->title('নতুন রাঁধুনি যোগ হয়েছে: '.$kitchen->display_name)
                    ->body($kitchen->isApproved() ? 'অনুমোদনও দেওয়া হয়েছে।' : 'অনুমোদনের অপেক্ষায়।')
                    ->success()->send();
                $livewire->redirect(KitchenResource::getUrl('view', ['record' => $kitchen]));
            });
    }

    public static function shahidar(): Action
    {
        return self::base('cloneShahidar', 'কপি করে নতুন এলাকা ম্যানেজার')
            ->schema(fn () => self::withNewPhone(ShahidarResource::createForm(), function (string $phone): ?string {
                return User::where('phone', $phone)->get()->contains(fn (User $u) => $u->isShahidar())
                    ? 'এই নম্বরে আগে থেকেই একজন এলাকা ম্যানেজার আছেন।' : null;
            }))
            ->fillForm(fn (User $record) => [
                'name' => $record->name,
                'all_areas' => (bool) $record->all_areas,
                'area_ids' => $record->shahidarAreas()->pluck('areas.id')->all(),
            ])
            ->action(function (array $data, $livewire) {
                $user = ShahidarResource::createShahidar($data);
                Notification::make()->title('নতুন এলাকা ম্যানেজার যোগ হয়েছে: '.$user->name)->success()->send();
                $livewire->redirect(ShahidarResource::getUrl('view', ['record' => $user]));
            });
    }

    private static function base(string $name, string $heading): Action
    {
        return Action::make($name)
            ->label(self::LABEL)
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->modalHeading($heading)
            ->modalDescription(self::HINT)
            ->modalSubmitActionLabel('নতুন হিসেবে যোগ করুন')
            ->extraModalWindowAttributes(['data-voice-form' => 'bn-BD']);
    }

    /** The add-form's fields, with the phone refusing someone who is already this kind of person. */
    private static function withNewPhone(array $fields, Closure $taken): array
    {
        foreach ($fields as $field) {
            if ($field instanceof TextInput && $field->getName() === 'phone') {
                $field->rule(fn () => function (string $attribute, mixed $value, Closure $fail) use ($taken) {
                    $phone = PhoneNumber::normalize((string) $value);
                    if ($phone && ($message = $taken($phone))) {
                        $fail($message);
                    }
                });
            }
        }

        return $fields;
    }

    /** A pin as "lat, lng", which the location box reads back (admin only). */
    private static function pin(?GeoPoint $point): ?string
    {
        return $point ? sprintf('%.6f, %.6f', $point->lat, $point->lng) : null;
    }
}
