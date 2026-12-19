<?php

namespace App\Filament\Resources\PriceGuides;

use App\Filament\Actions\CloneAction;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\PriceGuides\Pages\ManagePriceGuides;
use App\Filament\Support\FeatureGate;
use App\Models\PriceGuide;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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

    protected static ?string $modelLabel = 'সম্ভাব্য দাম';

    protected static ?string $pluralModelLabel = 'সম্ভাব্য দামের তালিকা';

    protected static ?string $navigationLabel = 'সম্ভাব্য দামের তালিকা';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')->label('খাবার')->placeholder('ভাত, চিকেন দোপেঁয়াজা, সবজি')->required()->maxLength(200)->columnSpanFull(),
                TextInput::make('price_taka')->label('প্লেটপ্রতি দাম (৳)')
                    ->helperText('গৃহিণী যে দাম লিখবেন। উনি কত পাবেন, তা "গৃহিণীর ফি ও কাটা"-র নিয়মে অ্যাপ নিজেই দেখায়।')
                    ->numeric()->integer()->minValue(1)->maxValue(5000)->required()
                    ->formatStateUsing(fn ($record) => $record ? intdiv($record->price_paisa, 100) : null),
                TextInput::make('sort_order')->label('ক্রম')->numeric()->default(0),
                Toggle::make('is_active')->label('গৃহিণীরা দেখবেন')->default(true),
            ]);
    }

    /** The form keeps taka; the table keeps paisa. */
    public static function withPaisa(array $data): array
    {
        $data['price_paisa'] = (int) $data['price_taka'] * 100;
        unset($data['price_taka']);

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn ($query) => $query->orderBy('price_paisa')->orderBy('sort_order'))
            ->columns([
                TextColumn::make('price_paisa')->label('দাম')->formatStateUsing(fn (int $state) => '৳'.intdiv($state, 100))->sortable()->weight('bold'),
                TextColumn::make('title')->label('খাবার')->searchable()->wrap(),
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
