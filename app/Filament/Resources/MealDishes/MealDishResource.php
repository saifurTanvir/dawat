<?php

namespace App\Filament\Resources\MealDishes;

use App\Filament\Actions\CloneAction;
use App\Filament\Clusters\Prices;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\MealDishes\Pages\ManageMealDishes;
use App\Filament\Support\FeatureGate;
use App\Models\MealDish;
use App\Models\MealIngredient;
use App\Models\Order;
use App\Services\Money\MealCalculator;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** F175: what a cook can put on a plate in the calculator, and how its cost is made. */
class MealDishResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = MealDish::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $cluster = Prices::class; // owner, 22 Dec: a tab of "খাবারের দাম"

    protected static ?string $modelLabel = 'খাবার (দাম হিসাব)';

    protected static ?string $pluralModelLabel = 'দাম হিসাবের খাবার';

    protected static ?string $navigationLabel = 'দাম হিসাবের খাবার';

    protected static ?int $navigationSort = 8;

    public static function form(Schema $schema): Schema
    {
        $unit = fn (Get $get) => MealIngredient::find($get('meal_ingredient_id'))?->quantityUnit() ?? 'গ্রাম';

        return $schema->components([
            Select::make('section')->label('কোন ভাগে')->options(MealDish::SECTIONS)->required()->live(),
            TextInput::make('group')->label('দল (মূল তরকারির জন্য)')->datalist(MealDish::GROUPS)->maxLength(40)
                ->placeholder('মুরগি, মাছ, মাংস, ডিম…')->visible(fn (Get $get) => $get('section') === 'main'),
            TextInput::make('name')->label('খাবারের নাম')->placeholder('ব্রয়লার তরকারি (২ পিস)')->required()->maxLength(120)->columnSpanFull(),
            Select::make('meal_ingredient_id')->label('মূল জিনিস')->relationship('ingredient', 'name')->searchable()->preload()->live()
                ->helperText('দাম আসে "বাজারদর" থেকে। কিছু না থাকলে (যেমন সালাদ) ফাঁকা রাখুন।'),
            TextInput::make('quantity')->label(fn (Get $get) => 'কতটুকু ('.$unit($get).')')->numeric()->minValue(0)->default(0),
            TextInput::make('yield_percent')->label('কাটা-ধোয়ার পর কত % থাকে')->numeric()->integer()->minValue(1)->maxValue(100)->default(100)
                ->helperText('জীবিত ব্রয়লার ~৭০%, সোনালি ~৬৮%, রুই ~৮৫%। বাকিগুলো ১০০।'),
            TextInput::make('oil_ml')->label('তেল (মিলি)')->numeric()->integer()->minValue(0)->default(0),
            TextInput::make('other_taka')->label('মসলা, পেঁয়াজ, অন্যান্য (৳)')->numeric()->minValue(0)->step(0.5)->default(0)
                ->formatStateUsing(fn ($record) => $record ? $record->other_paisa / 100 : 0),
            TextInput::make('sort_order')->label('ক্রম')->numeric()->default(0),
            Toggle::make('is_active')->label('গৃহিণীরা দেখবেন')->default(true),
        ])->columns(2);
    }

    public static function withPaisa(array $data): array
    {
        $data['other_paisa'] = (int) round((float) ($data['other_taka'] ?? 0) * 100);
        unset($data['other_taka']);
        if (($data['section'] ?? null) !== 'main') {
            $data['group'] = null;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        $oil = app(MealCalculator::class)->defaultOil();

        return $table
            ->defaultSort(fn ($query) => $query->orderByRaw("FIELD(section, 'rice','main','side','bhorta','dal','extra')")->orderBy('sort_order'))
            ->modifyQueryUsing(fn ($query) => $query->with('ingredient'))
            ->columns([
                TextColumn::make('section')->label('ভাগ')->badge()->formatStateUsing(fn (string $state) => MealDish::SECTIONS[$state] ?? $state),
                TextColumn::make('group')->label('দল')->placeholder('—'),
                TextColumn::make('name')->label('খাবার')->searchable()->weight('bold')->wrap(),
                TextColumn::make('ingredient.name')->label('মূল জিনিস')->placeholder('—')->toggleable(),
                TextColumn::make('cost')->label('এক প্লেটে খরচ')
                    ->state(fn (MealDish $record) => '৳'.Order::banglaDigits(number_format($record->costPaisa($oil) / 100, 1)))
                    ->tooltip($oil ? 'তেল: '.$oil->name : null),
                IconColumn::make('is_active')->label('দেখায়')->boolean(),
            ])
            ->filters([SelectFilter::make('section')->label('ভাগ')->options(MealDish::SECTIONS)])
            ->recordActions([
                EditAction::make()->mutateDataUsing(fn (array $data) => self::withPaisa($data)),
                CloneAction::make()->schema(fn (Schema $schema) => self::form($schema))
                    ->fillUsing(fn (array $data, $record) => [...$data, 'other_taka' => $record->other_paisa / 100])
                    ->mutateDataUsing(fn (array $data) => self::withPaisa($data)),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageMealDishes::route('/')];
    }
}
