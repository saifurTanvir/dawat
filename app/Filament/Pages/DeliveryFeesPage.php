<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\TripFare as TripFareRow;
use App\Services\Delivery\TripFare;
use App\Services\Geo\LaunchZones;
use App\Services\Money\DeliveryFees;
use App\Services\Money\ShahidarPay;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Owner, 3 Dec: what a customer pays for delivery per plate, on top of the
 * cook's price — for everyone, per zone, or per area (the area's own wins).
 */
class DeliveryFeesPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.delivery-fees';

    protected static ?string $slug = 'delivery-fees';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'গ্রাহকের ডেলিভারি চার্জ';

    protected static ?string $title = 'গ্রাহকের ডেলিভারি চার্জ';

    protected static ?int $navigationSort = 6;

    protected function getHeaderActions(): array
    {
        return [$this->tripFareAction(), $this->editAction(), $this->amPayAction()];
    }

    public function editAction(): Action
    {
        $zones = array_keys(LaunchZones::GROUPS);

        return Action::make('edit')
            ->label('চার্জ বদলান')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalDescription('প্রতি প্লেট, টাকায়। নতুন বক্স থেকে লাগবে; আগের বক্সের দাম বদলাবে না। কোনো এলাকার নিজের চার্জ থাকলে সেটাই আগে — সেটা এলাকা পাতায় বসান।')
            ->fillForm(function () use ($zones) {
                $s = AppSetting::get(DeliveryFees::KEY);
                $data = ['global' => intdiv((int) ($s['global'] ?? 0), 100)];
                foreach ($zones as $i => $zone) {
                    $fee = $s['zones'][$zone] ?? null;
                    $data['zone_'.$i] = $fee === null ? null : intdiv((int) $fee, 100);
                }

                return $data;
            })
            ->schema([
                TextInput::make('global')->label('সবার জন্য (৳)')->numeric()->required()->minValue(0)->maxValue(500),
                Section::make('জোন ধরে')->description('খালি রাখলে সেই জোনে "সবার জন্য" চার্জ।')->schema(
                    collect($zones)->map(fn (string $zone, int $i) => TextInput::make('zone_'.$i)->label($zone.' (৳)')
                        ->numeric()->minValue(0)->maxValue(500)->placeholder('সবার চার্জ'))->all(),
                )->columns(2),
            ])
            ->action(function (array $data) use ($zones) {
                $out = ['global' => DeliveryFees::fromTaka($data['global']), 'zones' => []];
                foreach ($zones as $i => $zone) {
                    if (filled($data['zone_'.$i] ?? null)) {
                        $out['zones'][$zone] = DeliveryFees::fromTaka($data['zone_'.$i]);
                    }
                }
                AppSetting::put(DeliveryFees::KEY, $out, auth()->user());
                Notification::make()->title('ডেলিভারি চার্জ রাখা হয়েছে')->success()->send();
            });
    }

    /** F182: Dawat paid an office's receiver what the trips owed them. */
    public function receiverPaid(int $companyId): void
    {
        abort_unless(auth()->user()?->hasRole(Roles::ADMIN), 403);
        $n = TripFareRow::where('receiver_pay_paisa', '>', 0)->whereNull('receiver_paid_at')
            ->whereIn('office_drop_id', OfficeDrop::where('company_id', $companyId)->select('id'))
            ->update(['receiver_paid_at' => now()]);
        Notification::make()->title('রিসিভারকে দেওয়া লেখা হলো ('.Order::banglaDigits((string) $n).' ট্রিপ)')->success()->send();
    }

    /** F179 (owner, 10 Dec): an office trip's fare. */
    public function tripFareAction(): Action
    {
        return Action::make('tripFare')
            ->label('ট্রিপের ভাড়া')
            ->icon(Heroicon::OutlinedMap)
            ->modalDescription('অফিসের এক ট্রিপ: বেস + (রাইডার থেকে প্রথম গৃহিণী, সর্বোচ্চ সীমা পর্যন্ত + গৃহিণী থেকে গৃহিণী + অফিস) প্রতি কিমি + প্রতি বাড়ি; কমপক্ষে আর সর্বোচ্চের মধ্যে। রাইডার লোকেশন না দিলে প্রথম অংশ ০। নতুন ট্রিপ থেকে লাগবে।')
            ->fillForm(fn () => collect(TripFare::settings())->map(fn (int $v, string $k) => in_array($k, TripFare::TAKA_KEYS, true) ? $v / 100 : $v)->all())
            ->schema(collect(TripFare::LABELS)->map(fn (string $label, string $key) => TextInput::make($key)->label($label)->numeric()->required()->minValue($key === 'trip_plates' ? 1 : 0)
                ->maxValue(match ($key) {
                    'first_leg_max_m' => 20000, 'trip_plates' => 100, 'receiver_pct' => 100, default => 5000
                }))->values()->all())
            ->action(function (array $data) {
                if ((float) $data['max'] < (float) $data['min']) {
                    Notification::make()->title('সর্বোচ্চ, কমপক্ষের চেয়ে কম হতে পারে না')->danger()->send();

                    return;
                }
                TripFare::save(collect($data)->map(fn ($v, string $k) => in_array($k, TripFare::TAKA_KEYS, true) ? (int) round((float) $v * 100) : (int) $v)->all(), auth()->user());
                Notification::make()->title('ট্রিপের ভাড়া রাখা হয়েছে')->success()->send();
            });
    }

    /** Owner, 3 Dec: what an area manager earns per box he delivers. */
    public function amPayAction(): Action
    {
        return Action::make('amPay')
            ->label('এলাকা ম্যানেজারের আয়')
            ->icon(Heroicon::OutlinedUserCircle)
            ->color('gray')
            ->modalDescription('মাসিক বেতনে হলে তাঁর অ্যাপে "আমার আয়" দেখাবে না। প্রতি পার্সেলে হলে প্রতিটা বক্স পৌঁছে দিলে এলাকা ম্যানেজার কত পাবেন। নতুন পৌঁছানো বক্স থেকে লাগবে; আগেরগুলো বদলাবে না।')
            ->fillForm(function () {
                $r = ShahidarPay::rule();

                return ['type' => $r['type'], 'value' => match ($r['type']) {
                    'salary' => null,
                    'fixed' => intdiv($r['value'], 100),
                    default => $r['value'] / 100,
                }];
            })
            ->schema([
                Select::make('type')->label('কীভাবে')->options(ShahidarPay::TYPES)->required()->live(),
                TextInput::make('value')->numeric()->required()->minValue(0)
                    ->visible(fn ($get) => $get('type') !== 'salary')
                    ->label(fn ($get) => $get('type') === 'fixed' ? 'প্রতি প্লেট (৳)' : 'ডেলিভারি চার্জের কত %')
                    ->maxValue(fn ($get) => $get('type') === 'fixed' ? 500 : 100),
            ])
            ->action(function (array $data) {
                $value = $data['type'] === 'salary' ? 0 : (int) round(($data['value'] ?? 0) * 100);
                AppSetting::put(ShahidarPay::KEY, ['type' => $data['type'], 'value' => $value], auth()->user());
                Notification::make()->title('এলাকা ম্যানেজারের আয় রাখা হয়েছে')->success()->send();
            });
    }

    protected function getViewData(): array
    {
        $s = AppSetting::get(DeliveryFees::KEY);

        return [
            'global' => (int) ($s['global'] ?? 0),
            'zones' => collect(LaunchZones::GROUPS)->map(fn ($areas, $zone) => [
                'name' => $zone,
                'fee' => isset($s['zones'][$zone]) ? (int) $s['zones'][$zone] : null,
                'areas' => implode(', ', $areas),
            ])->values(),
            'areas' => Area::whereNotNull('delivery_fee_paisa')->orderBy('sort_order')->get(['id', 'name', 'delivery_fee_paisa']),
            'areasUrl' => AreaResource::getUrl('index'),
            'amPay' => ShahidarPay::text(),
            'tripFare' => TripFare::text(),
            'trips' => TripFareRow::with(['drop.company', 'shahidar'])->latest('id')->limit(20)->get(),
            // F182: what Dawat owes offices' paid receivers.
            'receiverDues' => TripFareRow::query()->where('receiver_pay_paisa', '>', 0)->whereNull('receiver_paid_at')
                ->join('office_drops', 'office_drops.id', '=', 'trip_fares.office_drop_id')
                ->join('companies', 'companies.id', '=', 'office_drops.company_id')
                ->groupBy('companies.id', 'companies.name', 'companies.receiver_name', 'companies.receiver_phone')
                ->selectRaw('companies.id AS company_id, companies.name, companies.receiver_name, companies.receiver_phone, COUNT(*) AS trips, SUM(trip_fares.receiver_pay_paisa) AS amount')
                ->get(),
        ];
    }
}
