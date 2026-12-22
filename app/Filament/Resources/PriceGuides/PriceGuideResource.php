<?php

namespace App\Filament\Resources\PriceGuides;

use App\Filament\Actions\CloneAction;
use App\Filament\Clusters\Prices;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Pages\MealCalculatorPage;
use App\Filament\Resources\PriceGuides\Pages\ManagePriceGuides;
use App\Filament\Support\FeatureGate;
use App\Models\PriceGuide;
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
use Filament\Tables\Table;
use UnitEnum;

/** F145: the meals and prices cooks see under "কোন খাবারের সম্ভাব্য দাম কত রাখবেন". */
class PriceGuideResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = PriceGuide::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyBangladeshi;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $cluster = Prices::class; // owner, 22 Dec: a tab of "খাবারের দাম"

    protected static ?string $modelLabel = 'সম্ভাব্য দাম';

    protected static ?string $pluralModelLabel = 'সম্ভাব্য দামের তালিকা';

    protected static ?string $navigationLabel = 'সম্ভাব্য দামের তালিকা';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')->label('খাবার')->placeholder('ভাত, চিকেন দোপেঁয়াজা, সবজি')->required()->maxLength(200)->columnSpanFull(),
                // Owner (22 Dec): pick the dishes and the price comes from the calculator (and follows market prices).
                Select::make('dish_ids')->label('কোন খাবারগুলো (ক্যালকুলেটর থেকে)')->multiple()->searchable()->live()
                    ->options(fn () => MealCalculatorPage::dishOptions())
                    ->helperText('বেছে দিলে দাম ক্যালকুলেটরের প্রস্তাবিত দাম থেকে নিজে আসবে, বাজারদর বদলালে নিজে বদলাবে। খালি রাখলে নিচে হাতে দাম লিখুন।')
                    ->columnSpanFull(),
                TextInput::make('price_taka')->label('প্লেটপ্রতি দাম (৳)')
                    ->helperText(fn ($get) => filled($get('dish_ids')) ? 'খাবার বেছে দেওয়া আছে, দাম ক্যালকুলেটর থেকে আসবে।' : 'গৃহিণী যে দাম লিখবেন। উনি কত পাবেন, তা "গৃহিণীর ফি ও কাটা"-র নিয়মে অ্যাপ নিজেই দেখায়।')
                    ->disabled(fn ($get) => filled($get('dish_ids')))
                    ->numeric()->integer()->minValue(1)->maxValue(5000)->required(fn ($get) => blank($get('dish_ids')))
                    ->formatStateUsing(fn ($record) => $record ? intdiv($record->price_paisa, 100) : null),
                TextInput::make('sort_order')->label('ক্রম')->numeric()->default(0),
                Toggle::make('is_active')->label('গৃহিণীরা দেখবেন')->default(true),
            ]);
    }

    /** The form keeps taka; the table keeps paisa. */
    public static function withPaisa(array $data): array
    {
        $data['dish_ids'] = filled($data['dish_ids'] ?? null) ? array_map('intval', $data['dish_ids']) : null;
        if (filled($data['price_taka'] ?? null)) {
            $data['price_paisa'] = (int) $data['price_taka'] * 100;
        }
        $data['price_paisa'] ??= 0; // made of dishes: the model sets it
        unset($data['price_taka']);

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn ($query) => $query->orderBy('price_paisa')->orderBy('sort_order'))
            ->columns([
                TextColumn::make('price_paisa')->label('দাম')->formatStateUsing(fn (int $state) => '৳'.intdiv($state, 100))->sortable()->weight('bold'),
                TextColumn::make('title')->label('খাবার')->searchable()->wrap()
                    ->description(fn (PriceGuide $g) => filled($g->dish_ids) ? '🧮 দাম ক্যালকুলেটর থেকে' : 'হাতে লেখা দাম'),
                IconColumn::make('is_active')->label('দেখায়')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->mutateDataUsing(fn (array $data) => self::withPaisa($data)),
                CloneAction::make()->schema(fn (Schema $schema) => self::form($schema)) // F156
                    ->fillUsing(fn (array $data, $record) => [...$data, 'price_taka' => intdiv($record->price_paisa, 100)])
                    ->mutateDataUsing(fn (array $data) => self::withPaisa($data)),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePriceGuides::route('/')];
    }
}
