<?php

namespace App\Filament\Resources\Offers;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Offers\Pages\ManageOffers;
use App\Filament\Support\FeatureGate;
use App\Models\Offer;
use App\Models\Order;
use App\Services\Money\Offers;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * F211 (owner, 18 Dec): offers an admin makes and puts on a customer's meal; each one's cost to Dawat
 * is counted apart (what customers were let off + what cooks kept of Dawat's fee).
 */
class OfferResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = Offer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $modelLabel = 'অফার';

    protected static ?string $pluralModelLabel = 'অফার';

    public static function form(Schema $schema): Schema
    {
        $pct = fn (string $name, string $label, string $help) => TextInput::make($name)->label($label)->numeric()->integer()
            ->minValue(0)->maxValue(100)->default(0)->suffix('%')->required()->helperText($help);

        return $schema->components([
            TextInput::make('name')->label('অফারের নাম')->required()->maxLength(80)->placeholder('যেমন: প্রথম সপ্তাহ — অর্ধেক দাম, ডেলিভারি ফ্রি'),
            Section::make('গ্রাহকের ছাড়')->columns(2)->schema([
                $pct('food_pct', 'খাবারের দামে ছাড়', '৫০ = অর্ধেক দাম। গৃহিণী তবু পুরো দাম পাবেন — বাকিটা দাওয়াত দেবে।'),
                $pct('delivery_pct', 'ডেলিভারি চার্জে ছাড়', '১০০ = ডেলিভারি ফ্রি। রাইডার আর অপারেশন হেড তবু পুরো ভাড়ার হিসাবে পাবেন।'),
                TextInput::make('cap_plate_paisa')->label('প্লেটপ্রতি সর্বোচ্চ দাম')->numeric()->integer()->minValue(1)->prefix('৳')->columnSpanFull()
                    ->formatStateUsing(fn ($state) => $state ? intdiv((int) $state, 100) : null)
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) $state * 100 : null)
                    ->helperText('যেমন ১২০: খাবার + ডেলিভারি + বক্স মিলিয়ে দাম যা-ই হোক, গ্রাহক প্লেটপ্রতি ৳১২০-এর বেশি দেবেন না — বাকিটা দাওয়াত দেবে। গৃহিণী আর রাইডার পুরো টাকাই পাবেন। দাম এর কম হলে কোনো ছাড় হবে না।'),
            ]),
            Section::make('গৃহিণীর ছাড়')->schema([
                $pct('cook_fee_pct', 'দাওয়াতের ফিতে ছাড়', '১০০ = এই বক্সে গৃহিণীর কাছ থেকে দাওয়াতের ফি (যেমন ৳১৫) নেওয়া হবে না।'),
            ]),
            TextInput::make('note')->label('নোট')->maxLength(300),
            Toggle::make('active')->label('চালু (বক্সে দেওয়া যাবে)')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        $tk = fn (int $p) => '৳'.Order::banglaDigits(number_format(intdiv($p, 100)));

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label('অফার')->weight('semibold')->description(fn (Offer $o) => $o->summary())->wrap(),
                TextColumn::make('boxes')->label('বক্স')->state(fn (Offer $o) => Order::banglaDigits((string) Offers::cost($o)['boxes'])),
                TextColumn::make('customer')->label('গ্রাহকের ছাড়')->state(fn (Offer $o) => $tk(Offers::cost($o)['customer'])),
                TextColumn::make('cook')->label('গৃহিণীর ফি ছাড়')->state(fn (Offer $o) => $tk(Offers::cost($o)['cook'])),
                TextColumn::make('total')->label('দাওয়াতের মোট খরচ')->state(fn (Offer $o) => $tk(Offers::cost($o)['total']))->weight('bold'),
                IconColumn::make('active')->label('চালু')->boolean(),
            ])
            ->recordActions([
                // Offers are switched off, not deleted, so their cost stays counted.
                EditAction::make()->mutateDataUsing(fn (array $data) => $data),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageOffers::route('/')];
    }
}
