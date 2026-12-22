<?php

namespace App\Filament\Resources\MealIngredients;

use App\Filament\Clusters\Prices;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\MealIngredients\Pages\ManageMealIngredients;
use App\Filament\Support\FeatureGate;
use App\Models\MealIngredient;
use App\Models\Order;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** F175: market prices the meal calculator uses. Change a price here and every dish's cost follows. */
class MealIngredientResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = MealIngredient::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $cluster = Prices::class; // owner, 22 Dec: a tab of "খাবারের দাম"

    protected static ?string $modelLabel = 'বাজারদর';

    protected static ?string $pluralModelLabel = 'বাজারদর (দাম হিসাবের জন্য)';

    protected static ?string $navigationLabel = 'বাজারদর';

    protected static ?int $navigationSort = 7;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('জিনিস')->placeholder('ব্রয়লার মুরগি (জীবিত)')->required()->maxLength(100),
            Select::make('kind')->label('ধরন')->options(MealIngredient::KINDS)->default('other')->required()
                ->helperText('চাল আর তেল এখানে চিহ্নিত থাকলে দাম হিসাবে বাছাই করা যায়।'),
            TextInput::make('price_taka')->label('দাম (৳)')->numeric()->minValue(0)->maxValue(100000)->step(0.5)->required()
                ->formatStateUsing(fn ($record) => $record ? $record->price_paisa / 100 : null),
            Select::make('unit')->label('প্রতি')->options(MealIngredient::UNITS)->default('kg')->required()
                ->helperText('মুরগির বাজারদর জীবিত মুরগির কেজি; কাটার পর কতটা থাকে তা খাবারে ঠিক করা হয়।'),
            TextInput::make('sort_order')->label('ক্রম')->numeric()->default(0),
            Toggle::make('is_active')->label('চালু')->default(true),
        ])->columns(2);
    }

    public static function withPaisa(array $data): array
    {
        $data['price_paisa'] = (int) round((float) $data['price_taka'] * 100);
        unset($data['price_taka']);

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn ($query) => $query->orderBy('sort_order')->orderBy('id'))
            ->columns([
                TextColumn::make('name')->label('জিনিস')->searchable()->weight('bold'),
                TextColumn::make('price_paisa')->label('দাম')
                    ->formatStateUsing(fn (int $state, MealIngredient $record) => '৳'.Order::banglaDigits(rtrim(rtrim(number_format($state / 100, 2, '.', ''), '0'), '.')).' / '.MealIngredient::UNITS[$record->unit]),
                TextColumn::make('kind')->label('ধরন')->badge()->formatStateUsing(fn (string $state) => MealIngredient::KINDS[$state] ?? $state),
                TextColumn::make('dishes_count')->label('খাবারে')->counts('dishes'),
                TextColumn::make('updated_at')->label('শেষ বদল')->since()->toggleable(),
                IconColumn::make('is_active')->label('চালু')->boolean(),
            ])
            ->filters([SelectFilter::make('kind')->label('ধরন')->options(MealIngredient::KINDS)])
            ->recordActions([
                EditAction::make()->mutateDataUsing(fn (array $data) => self::withPaisa($data)),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageMealIngredients::route('/')];
    }
}
