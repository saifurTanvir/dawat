<?php

namespace App\Filament\Resources\Kitchens;

use App\Enums\KitchenStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Concerns\SearchesByEnglishLetters;
use App\Filament\RelationManagers\KitchenOrdersRelationManager;
use App\Filament\RelationManagers\PairingsRelationManager;
use App\Filament\RelationManagers\PostsRelationManager;
use App\Filament\RelationManagers\SettlementsRelationManager;
use App\Filament\Resources\Kitchens\Pages\EditKitchen;
use App\Filament\Resources\Kitchens\Pages\ListKitchens;
use App\Filament\Resources\Kitchens\Pages\ViewKitchen;
use App\Filament\Resources\Kitchens\RelationManagers\PhonesRelationManager;
use App\Filament\Resources\Kitchens\RelationManagers\ReviewsRelationManager;
use App\Filament\Resources\Kitchens\Schemas\KitchenForm;
use App\Filament\Resources\Kitchens\Schemas\KitchenInfolist;
use App\Filament\Resources\Kitchens\Tables\KitchensTable;
use App\Filament\Support\FeatureGate;
use App\Models\Kitchen;
use App\Models\Order;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class KitchenResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;
    use SearchesByEnglishLetters;

    protected static ?string $model = Kitchen::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $navigationLabel = 'গৃহিণী (রান্নাঘর)';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'রান্নাঘর';

    protected static ?string $pluralModelLabel = 'রান্নাঘর';

    protected static ?string $recordTitleAttribute = 'display_name';

    /** F49: find a cook by name or phone from the admin search box. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['display_name', 'user.phone', 'user.name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['গৃহিণী' => $record->user?->name.' · '.$record->user?->phone];
    }

    /** Pending kitchens waiting for a decision, shown as a badge in the menu. */
    public static function getNavigationBadge(): ?string
    {
        // New kitchens and contact numbers waiting for an admin.
        $pending = Kitchen::where('status', KitchenStatus::Pending)
            ->orWhere('pending_contact_method', 'admin')
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /** Hovering the number says what it counts. */
    public static function getNavigationBadgeTooltip(): ?string
    {
        $pending = Kitchen::where('status', KitchenStatus::Pending)->count();
        $contact = Kitchen::where('pending_contact_method', 'admin')->where('status', '!=', KitchenStatus::Pending)->count();

        return collect([
            $pending ? Order::banglaDigits((string) $pending).' জন গৃহিণী অনুমোদনের অপেক্ষায়' : null,
            $contact ? Order::banglaDigits((string) $contact).' জনের যোগাযোগের নম্বর অনুমোদনের অপেক্ষায়' : null,
        ])->filter()->implode(' · ') ?: null;
    }

    public static function form(Schema $schema): Schema
    {
        return KitchenForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return KitchenInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return KitchensTable::configure($table);
    }

    public static function canCreate(): bool
    {
        // Cooks register themselves from the app.
        return false;
    }

    public static function getRelations(): array
    {
        return [KitchenOrdersRelationManager::class, PhonesRelationManager::class, PostsRelationManager::class, SettlementsRelationManager::class, PairingsRelationManager::class, ReviewsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKitchens::route('/'),
            'view' => ViewKitchen::route('/{record}'),
            'edit' => EditKitchen::route('/{record}/edit'),
        ];
    }
}
