<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\Area;
use App\Services\Geo\LaunchZones;
use App\Services\Money\DeliveryFees;
use App\Services\Money\ShahidarPay;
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
    use FeatureGate;

    protected string $view = 'filament.pages.delivery-fees';

    protected static ?string $slug = 'delivery-fees';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'গ্রাহকের ডেলিভারি চার্জ';

    protected static ?string $title = 'গ্রাহকের ডেলিভারি চার্জ';

    protected static ?int $navigationSort = 6;

    protected function getHeaderActions(): array
    {
        return [$this->editAction(), $this->amPayAction()];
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

    /** Owner, 3 Dec: what an area manager earns per box he delivers. */
    public function amPayAction(): Action
    {
        return Action::make('amPay')
            ->label('এলাকা ম্যানেজারের আয়')
            ->icon(Heroicon::OutlinedUserCircle)
            ->color('gray')
            ->modalDescription('প্রতিটা বক্স পৌঁছে দিলে এলাকা ম্যানেজার কত পাবেন। নতুন পৌঁছানো বক্স থেকে লাগবে; আগেরগুলো বদলাবে না।')
            ->fillForm(function () {
                $r = ShahidarPay::rule();

                return ['type' => $r['type'], 'value' => $r['type'] === 'fixed' ? intdiv($r['value'], 100) : $r['value'] / 100];
            })
            ->schema([
                Select::make('type')->label('কীভাবে')->options(ShahidarPay::TYPES)->required()->live(),
                TextInput::make('value')->numeric()->required()->minValue(0)
                    ->label(fn ($get) => $get('type') === 'fixed' ? 'প্রতি প্লেট (৳)' : 'ডেলিভারি চার্জের কত %')
                    ->maxValue(fn ($get) => $get('type') === 'fixed' ? 500 : 100),
            ])
            ->action(function (array $data) {
                $value = $data['type'] === 'fixed' ? (int) round($data['value'] * 100) : (int) round($data['value'] * 100);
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
        ];
    }
}
