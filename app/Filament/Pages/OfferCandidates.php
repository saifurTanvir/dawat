<?php

namespace App\Filament\Pages;

use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Filament\Actions\OfferActions;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\Links;
use App\Models\Customer;
use App\Models\CustomerPause;
use App\Models\Kitchen;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use App\Support\PhoneNumber;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * F216 (owner, 18 Dec): who to give an offer to. Customers who stopped ordering (nothing for a week,
 * or one box and then nothing for three days) and cooks with no box in two weeks, each with a
 * "কয়েক দিনের অফার" button (F213) on the row. Anyone with an offer running is left out. Admins only.
 */
class OfferCandidates extends Page implements HasTable
{
    use InAdminMenu; // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use InteractsWithTable;

    protected string $view = 'filament.pages.offer-candidates';

    protected static ?string $slug = 'offer-candidates';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $navigationLabel = 'অফার কাকে দেবেন';

    protected static ?string $title = 'অফার কাকে দেবেন';

    protected static ?int $navigationSort = 60;

    #[Url]
    public string $list = 'customers';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public function getSubheading(): ?string
    {
        return $this->list === 'cooks'
            ? 'অনুমোদিত, পিন আছে, কিন্তু গত ১৪ দিনে একটাও বক্স নেই। অফার চলছে এমন গৃহিণী বাদ।'
            : 'যিনি ৭ দিন কিছু নেননি, বা একবার নিয়ে ৩ দিন থেমে আছেন। বিরতিতে থাকা বা অফার চলছে এমন গ্রাহক বাদ।';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('customers')->label('গ্রাহক')->icon(Heroicon::OutlinedUsers)->color($this->list === 'cooks' ? 'gray' : 'primary')->url(static::getUrl(['list' => 'customers'])),
            Action::make('cooks')->label('গৃহিণী')->icon(Heroicon::OutlinedHome)->color($this->list === 'cooks' ? 'primary' : 'gray')->url(static::getUrl(['list' => 'cooks'])),
        ];
    }

    private static function today(): string
    {
        return now('Asia/Dhaka')->toDateString();
    }

    /** Customers on and not paused, whose boxes have stopped. */
    public static function customerQuery()
    {
        $live = "o.customer_id = customers.id and o.status not in ('cancelled','failed')";
        $last = "(select max(o.service_date) from orders o where $live)";
        $count = "(select count(*) from orders o where $live)";
        $today = self::today();

        return Customer::query()
            ->selectRaw("customers.*, $last as last_order, $count as orders_n")
            ->where('status', CustomerStatus::Active)
            ->whereRaw("($last < ? or ($count = 1 and $last < ?))", [now('Asia/Dhaka')->subDays(7)->toDateString(), now('Asia/Dhaka')->subDays(3)->toDateString()])
            ->whereNotIn('id', CustomerPause::covering($today)->select('customer_id'))
            ->whereNotIn('id', OfferGrant::runningOn($today)->whereNotNull('customer_id')->select('customer_id'));
    }

    /** Approved cooks with a pin and no box in two weeks. */
    public static function kitchenQuery()
    {
        $today = self::today();

        return Kitchen::query()
            ->where('status', KitchenStatus::Approved)->whereNotNull('location')
            ->whereDoesntHave('orders', fn ($q) => $q->whereDate('service_date', '>=', now('Asia/Dhaka')->subDays(14)->toDateString())->whereNotIn('status', ['cancelled', 'failed']))
            ->whereNotIn('id', OfferGrant::runningOn($today)->whereNotNull('kitchen_id')->select('kitchen_id'));
    }

    private static function tel(?string $phone): ?string
    {
        return $phone ? 'tel:+'.PhoneNumber::international($phone) : null;
    }

    public function table(Table $table): Table
    {
        $table->recordActionsPosition(RecordActionsPosition::BeforeColumns)->paginated([25, 50, 100]);

        if ($this->list === 'cooks') {
            return $table->query(fn () => self::kitchenQuery()->with(['user', 'area']))
                ->defaultSort('display_name')->searchable()
                ->columns([
                    TextColumn::make('display_name')->label('গৃহিণী')->weight('semibold')->searchable()
                        ->description(fn (Kitchen $k) => $k->user?->phone)->url(fn (Kitchen $k) => Links::kitchen($k->id)),
                    TextColumn::make('area.name')->label('এলাকা'),
                ])
                ->recordActions([
                    Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->url(fn (Kitchen $k) => self::tel($k->user?->phone)),
                    OfferActions::grant(),
                ]);
        }

        return $table->query(fn () => self::customerQuery()->with(['user', 'area']))
            ->defaultSort('last_order', 'asc')
            ->columns([
                TextColumn::make('user.name')->label('গ্রাহক')->weight('semibold')->searchable()
                    ->description(fn (Customer $c) => $c->user?->phone)->url(fn (Customer $c) => Links::person($c->user)),
                TextColumn::make('area.name')->label('এলাকা'),
                TextColumn::make('orders_n')->label('মোট বক্স')->formatStateUsing(fn ($state) => Order::banglaDigits((string) $state))->sortable(),
                TextColumn::make('last_order')->label('শেষ বক্স')->sortable()
                    ->formatStateUsing(fn ($state) => $state ? BnDate::day((string) $state) : '—'),
            ])
            ->recordActions([
                Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->url(fn (Customer $c) => self::tel($c->user?->phone)),
                OfferActions::grant(),
            ]);
    }
}
