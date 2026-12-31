<?php

namespace App\Filament\Resources\Shahidars;

use App\Actions\EnsurePerson;
use App\Filament\Actions\CloneActions;
use App\Filament\Actions\RemarkActions;
use App\Filament\Actions\RemovalActions;
use App\Filament\Actions\ViewAsAction;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Concerns\SearchesByEnglishLetters;
use App\Filament\RelationManagers\KitchenActionsRelationManager;
use App\Filament\RelationManagers\ShahidarOrdersRelationManager;
use App\Filament\RelationManagers\ShahidarPairingsRelationManager;
use App\Filament\RelationManagers\ShahidarReviewsRelationManager;
use App\Filament\RelationManagers\ShahidarSettlementsRelationManager;
use App\Filament\Resources\Shahidars\Pages\ManageShahidars;
use App\Filament\Resources\Shahidars\Pages\ViewShahidar;
use App\Filament\Support\EnglishSearch;
use App\Filament\Support\FeatureGate;
use App\Filament\Support\PhoneField;
use App\Filament\Tables\PhoneColumn;
use App\Models\Area;
use App\Models\User;
use App\Services\Geo\LaunchZones;
use App\Services\Money\ShahidarPay;
use App\Support\ContactHours;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** F24: trusted local runners and the areas (zones) they serve. */
class ShahidarResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;
    use SearchesByEnglishLetters;

    protected static ?string $model = User::class;

    protected static ?string $slug = 'shahidars';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $modelLabel = 'এলাকা ম্যানেজার';

    protected static ?string $pluralModelLabel = 'এলাকা ম্যানেজার';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->role(Roles::SHAHIDAR);
    }

    /**
     * Owner (20 Dec): "সব এলাকা" (every area, also ones added later), or areas picked one by one —
     * with a whole zone added in one go.
     *
     * @return array<int, mixed>
     */
    public static function areaFields(string $areasField = 'shahidarAreas'): array
    {
        $areas = $areasField === 'shahidarAreas'
            ? Select::make('shahidarAreas')->relationship('shahidarAreas', 'name')->preload()
            : Select::make($areasField)->options(fn () => Area::active()->orderBy('sort_order')->pluck('name', 'id'));

        return [
            Toggle::make('all_areas')->label('সব এলাকায় কাজ করেন')->live()
                ->helperText('চালু করলে সব এলাকা — পরে নতুন এলাকা যোগ হলে সেটাও। এলাকার নিজের ম্যানেজার থাকলে নতুন জুটি আর বক্সে তাঁর নাম আগে আসে; ইনি ব্যাকআপ।'),
            Select::make('zone_pick')->label('পুরো জোন যোগ করুন')->multiple()->dehydrated(false)->live()
                ->options(fn () => collect(LaunchZones::GROUPS)->keys()->values()->all())
                ->helperText('জোন বাছলে তার সব এলাকা নিচের ঘরে যোগ হবে; চাইলে পরে এক-দুটো বাদ দিন।')
                ->afterStateUpdated(function ($state, Set $set, Get $get) use ($areasField) {
                    $ids = collect($state ?? [])->flatMap(fn ($k) => LaunchZones::areaIds((int) $k));
                    $set($areasField, collect($get($areasField) ?? [])->merge($ids)->map(fn ($id) => (string) $id)->unique()->values()->all());
                    $set('zone_pick', []);
                })
                ->hidden(fn (Get $get) => (bool) $get('all_areas')),
            $areas->label('কোন এলাকায় কাজ করবেন')
                ->getSearchResultsUsing(EnglishSearch::selectResults(...))
                ->multiple()
                ->required(fn (Get $get) => ! $get('all_areas'))
                ->hidden(fn (Get $get) => (bool) $get('all_areas')),
        ];
    }

    public static function createForm(): array
    {
        return [
            PhoneField::make()
                ->helperText('এই নম্বর দিয়ে OTP-তে লগইন করবেন। আগে থেকে অ্যাকাউন্ট থাকলে সেটাতেই এলাকা ম্যানেজার রোল যোগ হবে।'),
            TextInput::make('name')->label('নাম')->required()->maxLength(60),
            ...self::areaFields('area_ids'),
            Select::make('am_pay')->label('আয়ের নিয়ম')->options(ShahidarPay::MODES)->default('salary')->required()->native(false)
                ->afterStateHydrated(fn ($component, $record) => $component->state($record?->am_pay === 'parcel' ? 'parcel' : 'salary'))
                ->helperText(fn () => 'মাসিক বেতনে অ্যাপে "আমার আয়" দেখায় না। প্রতি পার্সেলে: '.ShahidarPay::rateText().' (রেট সবার জন্য একই — "ডেলিভারি চার্জ" পাতায়)। নতুন পৌঁছানো বক্স থেকে লাগবে।'),
        ];
    }

    /** Creates or promotes the user, then sets their areas. */
    public static function createShahidar(array $data): User
    {
        $user = app(EnsurePerson::class)($data['phone'], $data['name'], Roles::SHAHIDAR);
        $user->forceFill(['all_areas' => (bool) ($data['all_areas'] ?? false), 'am_pay' => ($data['am_pay'] ?? 'salary') === 'parcel' ? 'parcel' : 'salary'])->save();
        $user->shahidarAreas()->sync($data['area_ids'] ?? []);

        return $user;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('নাম')->required()->maxLength(60),
            ...self::areaFields(),
            // F262 (owner, 31 Dec)
            Select::make('am_pay')->label('আয়ের নিয়ম')->options(ShahidarPay::MODES)->default('salary')->required()->native(false)
                ->afterStateHydrated(fn ($component, $record) => $component->state($record?->am_pay === 'parcel' ? 'parcel' : 'salary'))
                ->helperText(fn () => 'মাসিক বেতনে অ্যাপে "আমার আয়" দেখায় না। প্রতি পার্সেলে: '.ShahidarPay::rateText().' (রেট সবার জন্য একই — "ডেলিভারি চার্জ" পাতায়)। নতুন পৌঁছানো বক্স থেকে লাগবে।'),
        ]);
    }

    /** F49: a shahidar's page. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('সারাংশ')->columnSpanFull()->schema([ViewEntry::make('history_summary')->label('সারাংশ')->hiddenLabel()->view('filament.history.summary-shahidar')]),
            Section::make('এলাকা ম্যানেজার')->columns(3)->schema([
                TextEntry::make('name')->label('নাম'),
                TextEntry::make('phone')->label('ফোন')->copyable(),
                TextEntry::make('status')->label('অবস্থা')->badge(),
                TextEntry::make('areas_label')->label('এলাকা')->state(fn (User $record) => $record->all_areas ? ['সব এলাকা'] : $record->shahidarAreas->pluck('name')->all())->badge()->color('success'),
                TextEntry::make('am_pay')->label('আয়ের নিয়ম')->state(fn (User $record) => ShahidarPay::text($record)), // F262
                TextEntry::make('call_now')->label('কল করা যাবে?')->state(fn (User $record) => ContactHours::adminLine($record))->columnSpan(2),
            ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [ShahidarOrdersRelationManager::class, ShahidarSettlementsRelationManager::class, ShahidarPairingsRelationManager::class, KitchenActionsRelationManager::class, ShahidarReviewsRelationManager::class];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'phone'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return 'এলাকা ম্যানেজার: '.($record->name ?: $record->phone);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->recordUrl(fn (User $record) => self::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->label('নাম')->searchable()->weight('semibold'),
                PhoneColumn::make('phone'),
                TextColumn::make('areas_label')->label('এলাকা')->state(fn (User $record) => $record->all_areas ? ['সব এলাকা'] : $record->shahidarAreas->pluck('name')->all())->badge()->color('success'),
                TextColumn::make('status')->label('অবস্থা')->badge(),
                TextColumn::make('am_pay')->label('আয়')->state(fn (User $record) => ShahidarPay::MODES[$record->am_pay === 'parcel' ? 'parcel' : 'salary'])->badge()->color(fn (User $record) => $record->am_pay === 'parcel' ? 'warning' : 'gray'), // F262
                // F63
                RemarkActions::column(),
            ])
            ->recordActions([
                // F158 (owner, 7 Dec): open his app straight from the list, as on his page.
                ViewAsAction::make(fn (User $u) => $u, 'অ্যাপ দেখুন', 'shahidar'),
                RemarkActions::add(fn (User $u) => $u),
                EditAction::make(),
                CloneActions::shahidar(), // F155
                RemovalActions::removeShahidar(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageShahidars::route('/'),
            'view' => ViewShahidar::route('/{record}'),
        ];
    }
}
