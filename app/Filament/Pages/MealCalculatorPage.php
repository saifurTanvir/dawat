<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\Kitchen;
use App\Models\MealDish;
use App\Services\Money\MealCalculator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * F175: the team's side of the meal price calculator — the same plate builder
 * cooks have in the app (for any cook, or the general fee rule), and the
 * calculator's own settings: her work and profit per plate, gas, rounding, oil.
 */
class MealCalculatorPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.meal-calculator';

    protected static ?string $slug = 'meal-calculator';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'খাবারের দাম হিসাব';

    protected static ?string $title = 'খাবারের দাম হিসাব';

    protected static ?int $navigationSort = 6;

    public ?array $plate = [];

    public ?array $settings = [];

    public function mount(MealCalculator $calc): void
    {
        $s = $calc->settings();
        $this->settingsForm->fill([
            'profit_taka' => $s['profit_paisa'] / 100,
            'gas_taka' => $s['gas_paisa'] / 100,
            'round_to' => (string) $s['round_to'],
            'oil_id' => $calc->defaultOil()?->id,
        ]);
        $rice = MealDish::query()->active()->where('section', 'rice')->value('id');
        $this->plateForm->fill(['dish_ids' => array_values(array_filter([$rice])), 'oil_id' => $calc->defaultOil()?->id]);
    }

    public function plateForm(Schema $schema): Schema
    {
        $calc = app(MealCalculator::class);

        return $schema->statePath('plate')->components([
            Section::make('প্লেট বানান')->columns(2)->schema([
                Select::make('dish_ids')->label('প্লেটে যা যা থাকবে')->multiple()->searchable()->live()->columnSpanFull()
                    ->options(fn () => self::dishOptions())
                    ->helperText('গৃহিণীর অ্যাপের মতোই: ভাত, তারপর মূল তরকারি, সবজি, ভর্তা, ডাল।'),
                Select::make('oil_id')->label('তেল')->options(fn () => $calc->oils()->pluck('name', 'id'))->live()->selectablePlaceholder(false),
                Select::make('kitchen_id')->label('কোন গৃহিণীর নিয়মে (ঐচ্ছিক)')->live()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Kitchen::query()->where('name', 'like', "%{$search}%")->limit(20)->pluck('name', 'id'))
                    ->getOptionLabelUsing(fn ($value) => Kitchen::find($value)?->name)
                    ->helperText('ফাঁকা রাখলে সবার জন্য যে ফি, সেটা ধরে।'),
                TextInput::make('price_taka')->label('নিজের দাম দিয়ে দেখুন (৳, ঐচ্ছিক)')->numeric()->integer()->minValue(1)->maxValue(5000)->live(onBlur: true),
            ]),
        ]);
    }

    public function settingsForm(Schema $schema): Schema
    {
        $calc = app(MealCalculator::class);

        return $schema->statePath('settings')->components([
            Section::make('হিসাবের নিয়ম')->collapsible()->collapsed()->columns(2)
                ->description('প্রস্তাবিত দাম = খরচ + দাওয়াতের ফি + গৃহিণীর পরিশ্রম ও লাভ, তারপর ওপরের দিকে রাউন্ড। বাজারদর আর খাবার বদলাতে: সেটিংস → "বাজারদর" আর "দাম হিসাবের খাবার"।')
                ->schema([
                    TextInput::make('profit_taka')->label('গৃহিণীর পরিশ্রম ও লাভ, প্রতি প্লেট (৳)')->numeric()->minValue(0)->maxValue(1000)->required(),
                    TextInput::make('gas_taka')->label('গ্যাস, প্রতি প্লেট (৳)')->numeric()->minValue(0)->maxValue(100)->step(0.5)->required(),
                    Select::make('round_to')->label('দাম রাউন্ড')->options(['100' => '১ টাকার ঘরে', '500' => '৫ টাকার ঘরে', '1000' => '১০ টাকার ঘরে'])->required()->selectablePlaceholder(false),
                    Select::make('oil_id')->label('শুরুতে কোন তেল ধরা থাকবে')->options(fn () => $calc->oils()->pluck('name', 'id'))->required(),
                ]),
        ]);
    }

    protected function getForms(): array
    {
        return ['plateForm', 'settingsForm'];
    }

    public function saveSettings(): void
    {
        $s = $this->settingsForm->getState();
        AppSetting::put(MealCalculator::KEY, [
            'profit_paisa' => (int) round((float) $s['profit_taka'] * 100),
            'gas_paisa' => (int) round((float) $s['gas_taka'] * 100),
            'round_to' => (int) $s['round_to'],
            'oil_id' => (int) $s['oil_id'],
        ], auth()->user());
        Notification::make()->title('হিসাবের নিয়ম রাখা হয়েছে')->body('গৃহিণীর অ্যাপেও এখন এই নিয়মে হিসাব হবে।')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ingredients')->label('বাজারদর')->icon(Heroicon::OutlinedShoppingCart)->color('gray')
                ->url(fn () => route('filament.admin.resources.meal-ingredients.index')),
            Action::make('dishes')->label('খাবারের তালিকা')->icon(Heroicon::OutlinedSquares2x2)->color('gray')
                ->url(fn () => route('filament.admin.resources.meal-dishes.index')),
        ];
    }

    /** @return array<string, array<int, string>> dishes grouped "ভাত", "মূল তরকারি — মুরগি", … */
    public static function dishOptions(): array
    {
        $options = [];
        foreach (MealDish::query()->active()->get() as $d) {
            $label = MealDish::SECTIONS[$d->section].($d->group ? ' — '.$d->group : '');
            $options[$label][$d->id] = $d->name;
        }

        return $options;
    }

    protected function getViewData(): array
    {
        $p = $this->plate ?? [];

        return [
            'quote' => app(MealCalculator::class)->quote(
                isset($p['kitchen_id']) ? Kitchen::find($p['kitchen_id']) : null,
                array_map('intval', $p['dish_ids'] ?? []),
                isset($p['oil_id']) ? (int) $p['oil_id'] : null,
                ! empty($p['price_taka']) ? (int) $p['price_taka'] * 100 : null,
            ),
        ];
    }
}
