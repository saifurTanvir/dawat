<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Support\FeatureGate;
use App\Filament\Support\FeeFields;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\FixedPlatePrice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** F56: what comes off a cook's price — for everyone, and who has their own. */
class CookFeesPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.cook-fees';

    protected static ?string $slug = 'cook-fees';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'গৃহিণীর ফি ও কাটা';

    protected static ?string $title = 'গৃহিণীর দাম থেকে কাটা';

    protected static ?int $navigationSort = 5;

    protected function getHeaderActions(): array
    {
        return [$this->editAction(), $this->boxAction(), $this->fixedPriceAction()];
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->label('সবার জন্য নিয়ম বদলান')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalDescription('যে এলাকা বা গৃহিণীর নিজের নিয়ম নেই, তাদের সবার জন্য। নতুন বক্স থেকে লাগবে; আগের বক্সের হিসাব বদলাবে না।')
            ->fillForm(fn () => AppSetting::get(CookFees::KEY))
            ->schema([
                FeeFields::part('platform_fee', CookFees::PART_LABELS['platform'], inherit: false),
                FeeFields::part('delivery_cut', CookFees::PART_LABELS['delivery'], inherit: false),
            ])
            ->action(function (array $data) {
                AppSetting::put(CookFees::KEY, [
                    'platform_fee_type' => $data['platform_fee_type'],
                    'platform_fee_value' => (int) $data['platform_fee_value'],
                    'delivery_cut_type' => $data['delivery_cut_type'],
                    'delivery_cut_value' => (int) $data['delivery_cut_value'],
                ], auth()->user());
                Notification::make()->title('নিয়ম রাখা হয়েছে')->success()->send();
            });
    }

    /** Owner (30 Dec): the one plate price for cooks who don't name their own. */
    public function fixedPriceAction(): Action
    {
        return Action::make('fixedPrice')
            ->label('ঠিক করা দাম')
            ->icon(Heroicon::OutlinedTag)
            ->color('gray')
            ->modalDescription('যে গৃহিণী নিজে দাম বলেন না (বেশিরভাগ), তাঁর প্রতিটা প্লেট এই দামে যায় — গ্রাহক এটাই খাবারের দাম দেখেন, সাথে আগের মতো বক্স আর ডেলিভারি। গৃহিণীর পাওনা এর থেকে আগের নিয়মে কাটা হয়। নতুন রান্নার কথা আর পোস্ট থেকে লাগবে।')
            ->fillForm(fn () => ['taka' => intdiv(FixedPlatePrice::paisa(), 100)])
            ->schema([
                TextInput::make('taka')->label('এক প্লেটের দাম (৳)')->numeric()->integer()->minValue(20)->maxValue(2000)->required(),
            ])
            ->action(function (array $data) {
                AppSetting::put(FixedPlatePrice::KEY, ['paisa' => (int) $data['taka'] * 100], auth()->user());
                Notification::make()->title('দাম রাখা হয়েছে: ৳'.Order::banglaDigits((string) (int) $data['taka']))->success()->send();
            });
    }

    /** F215: the food box's price and how it is shared — for everyone. */
    public function boxAction(): Action
    {
        return Action::make('box')
            ->label('বক্সের দাম')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->modalDescription('খাবারের বক্সের দাম সবার জন্য। এর যে ভাগ গৃহিণী দেবেন তা তাঁর টাকা থেকে কাটা হয়; বাকিটা গ্রাহকের দেখা দামের সাথে যোগ হয় (আলাদা লাইনে নয়, পূর্ণ টাকায় গোল করে)। শুধু ডেলিভারি দেওয়া বক্সে; নিজে এসে নিলে লাগে না। নতুন বক্স থেকে লাগবে; আগের বক্সের হিসাব বদলাবে না।')
            ->fillForm(fn () => ['taka' => BoxCost::setting()['paisa'] / 100, 'cook_pct' => BoxCost::setting()['cook_pct']])
            ->schema([
                TextInput::make('taka')->label('এক বক্সের দাম (৳)')->numeric()->minValue(0)->maxValue(200)->required(),
                TextInput::make('cook_pct')->label('গৃহিণী দেবেন কত শতাংশ (%)')->helperText('বাকিটা গ্রাহক দেবেন। যেমন ৪০ দিলে গৃহিণী ৪০%, গ্রাহক ৬০%।')
                    ->numeric()->minValue(0)->maxValue(100)->required(),
            ])
            ->action(function (array $data) {
                AppSetting::put(BoxCost::KEY, ['paisa' => (int) round(((float) $data['taka']) * 100), 'cook_pct' => (int) $data['cook_pct']], auth()->user());
                $s = BoxCost::perPlate();
                Notification::make()->title('বক্সের দাম রাখা হয়েছে')
                    ->body('প্রতি প্লেটে গ্রাহকের দামে যোগ ৳'.Order::banglaDigits((string) ($s['customer'] / 100)).', গৃহিণীর টাকা থেকে কাটা ৳'.Order::banglaDigits(rtrim(rtrim(number_format($s['cook'] / 100, 2), '0'), '.')).'।')
                    ->success()->send();
            });
    }

    protected function getViewData(): array
    {
        $fees = app(CookFees::class);
        $custom = fn ($query) => $query->whereNotNull('platform_fee_type')->orWhereNotNull('delivery_cut_type');

        return [
            'global' => $fees->rules(null),
            'example' => $fees->breakdown(null, 10000),
            'areas' => Area::where($custom)->orderBy('sort_order')->get()->map(fn (Area $a) => [
                'name' => $a->name,
                'rules' => self::own($a),
            ]),
            'kitchens' => Kitchen::where($custom)->with('area')->orderBy('display_name')->get()->map(fn (Kitchen $k) => [
                'name' => $k->display_name,
                'area' => $k->area?->name,
                'rules' => self::own($k),
                'example' => $fees->breakdown($k, 10000),
                'url' => KitchenResource::getUrl('edit', ['record' => $k]),
            ]),
            'labels' => CookFees::PART_LABELS,
            'box' => BoxCost::setting() + BoxCost::perPlate(),
        ];
    }

    /** The parts this area or cook sets itself; the rest follow the level above. */
    private static function own(Area|Kitchen $model): array
    {
        return collect(CookFees::PARTS)->map(fn ($column) => $model->{$column.'_type'}
            ? CookFees::ruleText(['type' => $model->{$column.'_type'}, 'value' => (int) $model->{$column.'_value'}])
            : 'ওপরের নিয়ম')->all();
    }
}
