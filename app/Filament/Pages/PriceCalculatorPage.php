<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Services\Money\PriceCalculator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * F116: try fee plans side by side — what the customer pays, what the cook and
 * rider get, and what Dawat keeps after VAT, gateway, risk fund and any new
 * item. Changing anything here charges nobody.
 */
class PriceCalculatorPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.price-calculator';

    protected static ?string $slug = 'price-calculator';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'দামের হিসাব (ক্যালকুলেটর)';

    protected static ?string $title = 'দামের হিসাব';

    protected static ?int $navigationSort = 6;

    /** The form, in taka and percent as typed. */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(self::toForm(app(PriceCalculator::class)->settings()));
    }

    public function form(Schema $schema): Schema
    {
        $rule = fn (string $prefix, string $label) => Grid::make(2)->schema([
            Select::make($prefix.'_type')->label($label)->options(PriceCalculator::TYPES)
                ->default('fixed')->selectablePlaceholder(false)->live(),
            TextInput::make($prefix.'_value')
                ->label(fn (Get $get) => $get($prefix.'_type') === 'percent' ? 'কত %' : 'কত টাকা')
                ->numeric()->minValue(0)->default(0)->live(onBlur: true),
        ]);

        return $schema->statePath('data')->components([
            Section::make('পরীক্ষার দাম ও রাইডার')
                ->description('গৃহিণী যে দাম লিখবেন তার কয়েকটা উদাহরণ, আর রাইডার প্রতি প্লেটে কত পাবেন। রাইডারের % হলে কাস্টমারের মোট দামের %।')
                ->columns(2)
                ->schema([
                    TagsInput::make('prices')->label('গৃহিণীর দাম (৳), প্রতিটা লিখে Enter')
                        ->placeholder('যেমন ১০০')->live()->columnSpanFull(),
                    $rule('rider', 'রাইডার পাবেন')->columnSpanFull(),
                ]),

            Section::make('প্ল্যান')
                ->description('প্রতিটা প্ল্যান: গৃহিণীর দাম থেকে কত কাটা, কাস্টমারের দামে কত যোগ। যত খুশি প্ল্যান পাশাপাশি দেখুন।')
                ->schema([
                    Repeater::make('plans')->hiddenLabel()->addActionLabel('প্ল্যান যোগ করুন')
                        ->live()->collapsible()->collapsed()->reorderable()->cloneable()
                        ->itemLabel(fn (array $state) => $state['name'] ?? null)
                        ->schema([
                            TextInput::make('name')->label('নাম')->required()->live(onBlur: true),
                            $rule('cook', 'গৃহিণীর দাম থেকে কাটা'),
                            $rule('customer', 'কাস্টমারের দামে যোগ'),
                            Select::make('round_to')->label('কাস্টমারের দাম রাউন্ড')->options(PriceCalculator::ROUNDING)
                                ->default(0)->selectablePlaceholder(false)->live()
                                ->helperText('ওপরের দিকে রাউন্ড; বাড়তি টাকা দাওয়াতের আয়ে যায়।'),
                        ]),
                ]),

            Section::make('খরচের আইটেম')
                ->description('দাওয়াতের ভাগ থেকে ওপর থেকে নিচে ক্রমে কাটা হয়। নতুন কিছু (বক্সের খরচ, ইনস্যুরেন্স…) এখানে যোগ করুন — টাকা বা %।')
                ->schema([
                    Repeater::make('items')->hiddenLabel()->addActionLabel('আইটেম যোগ করুন')
                        ->live()->reorderable()->columns(2)
                        ->schema([
                            TextInput::make('name')->label('নাম')->required()->live(onBlur: true),
                            Select::make('type')->label('ধরন')->options(PriceCalculator::TYPES)
                                ->default('percent')->selectablePlaceholder(false)->live(),
                            TextInput::make('value')
                                ->label(fn (Get $get) => $get('type') === 'percent' ? 'কত %' : 'প্রতি প্লেট কত টাকা')
                                ->numeric()->minValue(0)->default(0)->live(onBlur: true),
                            Select::make('base')->label('কিসের %')->options(PriceCalculator::BASES)
                                ->default('dawat')->selectablePlaceholder(false)->live()
                                ->visible(fn (Get $get) => $get('type') === 'percent'),
                            Toggle::make('inclusive')->label('দামের ভেতরে ধরা (VAT-এর মতো)')->inline(false)->live()
                                ->visible(fn (Get $get) => $get('type') === 'percent'),
                        ]),
                ]),

            Section::make('মাসের খরচ')
                ->description('বেতন, অফিস, মার্কেটিং — মাসে মোট কত। এটা থেকে ব্রেক-ইভেন হিসাব হয়।')
                ->columns(2)
                ->schema([
                    Repeater::make('monthly')->hiddenLabel()->addActionLabel('খরচ যোগ করুন')
                        ->live()->columns(2)->columnSpanFull()
                        ->schema([
                            TextInput::make('name')->label('খরচ')->required()->live(onBlur: true),
                            TextInput::make('amount')->label('মাসে কত টাকা')->numeric()->minValue(0)->default(0)->live(onBlur: true),
                        ]),
                    TextInput::make('days')->label('মাসে কত দিন ডেলিভারি')->numeric()->minValue(1)->maxValue(31)->default(26)->live(onBlur: true),
                    TextInput::make('plates_per_day')->label('দিনে কত প্লেট ধরে লাভ দেখবেন')->numeric()->minValue(0)->default(100)->live(onBlur: true),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('রাখুন')->icon(Heroicon::OutlinedCheck)
                ->action(function () {
                    AppSetting::put(PriceCalculator::KEY, self::fromForm($this->form->getState()), auth()->user());
                    Notification::make()->title('হিসাবের সেটিংস রাখা হয়েছে')->body('কারও ফি বদলায়নি — এটা শুধু হিসাব।')->success()->send();
                }),
            Action::make('reset')->label('শুরুর মানে ফিরুন')->icon(Heroicon::OutlinedArrowPath)->color('gray')
                ->requiresConfirmation()->modalDescription('রাখা সেটিংস মুছে শুরুর প্ল্যান আর খরচ বসবে।')
                ->action(function () {
                    AppSetting::put(PriceCalculator::KEY, PriceCalculator::defaults(), auth()->user());
                    $this->form->fill(self::toForm(PriceCalculator::defaults()));
                }),
        ];
    }

    protected function getViewData(): array
    {
        return [
            'result' => app(PriceCalculator::class)->calculate(self::fromForm($this->data ?? [])),
        ];
    }

    /** Stored (paisa, hundredths of a percent) → as typed (taka, percent). */
    public static function toForm(array $s): array
    {
        $num = fn ($v) => ((float) $v) / 100;
        $rule = fn (string $prefix, array $r) => [$prefix.'_type' => $r['type'] ?? 'fixed', $prefix.'_value' => $num($r['value'] ?? 0)];

        return [
            'prices' => array_map(fn ($p) => (string) $num($p), $s['prices'] ?? []),
            ...$rule('rider', $s['rider'] ?? []),
            'plans' => array_map(fn ($p) => [
                'name' => $p['name'] ?? '',
                ...$rule('cook', $p['cook'] ?? []),
                ...$rule('customer', $p['customer'] ?? []),
                'round_to' => (int) ($p['round_to'] ?? 0),
            ], $s['plans'] ?? []),
            'items' => array_map(fn ($i) => [
                'name' => $i['name'] ?? '', 'type' => $i['type'] ?? 'fixed', 'value' => $num($i['value'] ?? 0),
                'base' => $i['base'] ?? 'dawat', 'inclusive' => (bool) ($i['inclusive'] ?? false),
            ], $s['items'] ?? []),
            'monthly' => array_map(fn ($m) => ['name' => $m['name'] ?? '', 'amount' => $num($m['amount'] ?? 0)], $s['monthly'] ?? []),
            'days' => (int) ($s['days'] ?? 26),
            'plates_per_day' => (int) ($s['plates_per_day'] ?? 0),
        ];
    }

    /** As typed → stored. Bangla digits are read too. */
    public static function fromForm(array $d): array
    {
        $int = fn ($v) => (int) round(self::number($v) * 100);
        $rule = fn (string $prefix, array $r) => ['type' => ($r[$prefix.'_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed', 'value' => max(0, $int($r[$prefix.'_value'] ?? 0))];

        return [
            'prices' => array_values(array_filter(array_map($int, $d['prices'] ?? []), fn ($p) => $p > 0)),
            'rider' => $rule('rider', $d),
            'plans' => array_values(array_map(fn ($p) => [
                'name' => (string) ($p['name'] ?? ''),
                'cook' => $rule('cook', $p),
                'customer' => $rule('customer', $p),
                'round_to' => in_array((int) ($p['round_to'] ?? 0), array_keys(PriceCalculator::ROUNDING), true) ? (int) $p['round_to'] : 0,
            ], $d['plans'] ?? [])),
            'items' => array_values(array_map(fn ($i) => [
                'name' => (string) ($i['name'] ?? ''),
                'type' => ($i['type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed',
                'value' => max(0, $int($i['value'] ?? 0)),
                'base' => array_key_exists($i['base'] ?? '', PriceCalculator::BASES) ? $i['base'] : 'dawat',
                'inclusive' => (bool) ($i['inclusive'] ?? false),
            ], $d['items'] ?? [])),
            'monthly' => array_values(array_map(fn ($m) => ['name' => (string) ($m['name'] ?? ''), 'amount' => max(0, $int($m['amount'] ?? 0))], $d['monthly'] ?? [])),
            'days' => max(1, min(31, (int) self::number($d['days'] ?? 26))),
            'plates_per_day' => max(0, (int) self::number($d['plates_per_day'] ?? 0)),
        ];
    }

    private static function number(mixed $v): float
    {
        $v = strtr(trim((string) $v), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9', '৳' => '', ',' => '']);

        return is_numeric($v) ? (float) $v : 0.0;
    }
}
