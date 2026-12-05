<?php

namespace App\Filament\Pages;

use App\Enums\MealSlot;
use App\Filament\Actions\RemarkActions;
use App\Filament\Support\Links;
use App\Filament\Widgets\Dashboard\PeopleCards;
use App\Filament\Widgets\Dashboard\TodayBoard;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\User;
use App\Services\Admin\DashboardData;
use App\Services\Orders\Settlements;
use App\Support\AdminFeatures;
use App\Support\DhakaTime;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * F150 (owner, 5 Dec: "সবগুলো নম্বর ক্লিকেবল করে দাও"): every number on the dashboard
 * opens the very people or boxes behind it, with call and remarks right on the row.
 */
class DashboardList extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.dashboard-list';

    protected static ?string $slug = 'dashboard/list';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $list = 'cooks';

    #[Url]
    public ?int $zone = null;

    #[Url]
    public ?string $day = null;

    #[Url]
    public ?string $slot = null;

    #[Url]
    public ?int $area = null;

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(PeopleCards::class) || AdminFeatures::allows(TodayBoard::class);
    }

    /** Link for a dashboard number. Empty values are left out of the address. */
    public static function link(string $list, ?int $zone = null, ?string $day = null, ?string $slot = null, ?int $area = null): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        return static::getUrl(array_filter(['list' => $list, 'zone' => $zone, 'day' => $day === 'yesterday' ? 'yesterday' : null, 'slot' => $slot, 'area' => $area], fn ($v) => $v !== null));
    }

    private function kind(): string
    {
        return match (true) {
            str_starts_with($this->list, 'boxes_') => 'boxes',
            str_starts_with($this->list, 'customers') => 'customers',
            str_starts_with($this->list, 'managers') => 'managers',
            default => 'cooks',
        };
    }

    private function date(): string
    {
        return $this->day === 'yesterday' ? now(DhakaTime::TZ)->subDay()->toDateString() : now(DhakaTime::TZ)->toDateString();
    }

    private function zone(): ?int
    {
        return $this->zone !== null && array_key_exists($this->zone, DashboardData::zones()) ? $this->zone : null;
    }

    public function getTitle(): string|Htmlable
    {
        return DashboardData::LISTS[$this->list] ?? 'তালিকা';
    }

    public function getSubheading(): ?string
    {
        $where = $this->area !== null ? (Area::find($this->area)?->name ?? '') : ($this->zone() === null ? 'সব জোন' : DashboardData::zones()[$this->zone()]);
        $when = str_starts_with($this->list, 'boxes_') || in_array($this->list, ['managers_today', 'customers_paused'], true)
            ? ($this->day === 'yesterday' ? ' · গতকাল' : ' · আজ') : '';
        $slot = $this->slot ? ' · '.(MealSlot::tryFrom($this->slot)?->label() ?? '') : '';

        return $where.$when.$slot;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('ড্যাশবোর্ডে ফিরুন')->icon(Heroicon::OutlinedArrowLeft)->color('gray')->url(Dashboard::getUrl()),
        ];
    }

    /** Who gets the box: the regular customer, or the feed buyer. */
    private static function who(Order $o): ?User
    {
        return $o->customer?->user ?? $o->buyer;
    }

    private static function tel(?string $phone): ?string
    {
        return $phone ? 'tel:+'.PhoneNumber::international($phone) : null;
    }

    private static function wa(?string $phone): ?string
    {
        return $phone ? 'https://wa.me/'.PhoneNumber::international($phone) : null;
    }

    public function table(Table $table): Table
    {
        $data = app(DashboardData::class);
        // On a phone the call button must be in sight without scrolling sideways.
        $table->recordActionsPosition(RecordActionsPosition::BeforeColumns);

        return match ($this->kind()) {
            'boxes' => $this->boxes($table, $data),
            'customers' => $this->customers($table, $data),
            'managers' => $this->managers($table, $data),
            default => $this->cooks($table, $data),
        };
    }

    private function cooks(Table $table, DashboardData $data): Table
    {
        return $table
            ->query(fn () => $data->kitchenQuery($this->list, $this->zone(), $this->area, $this->slot)->with(['user', 'area', 'phones'])->withCount(['pairings as open_customers' => fn ($q) => $q->whereNull('ended_at')]))
            ->defaultSort('display_name')
            ->paginated([25, 50, 100])
            ->searchable()
            ->columns([
                TextColumn::make('display_name')->label('গৃহিণী')->weight('semibold')->searchable()
                    ->description(fn (Kitchen $k) => collect([$k->user?->phone])->merge($k->phones->map(fn ($p) => $p->line()))->filter()->implode(' · '))
                    ->url(fn (Kitchen $k) => Links::kitchen($k->id)),
                TextColumn::make('area.name')->label('এলাকা'),
                TextColumn::make('open_customers')->label('নিয়মিত গ্রাহক')->formatStateUsing(fn ($state) => Order::banglaDigits((string) $state)),
                TextColumn::make('daily_plates')->label('প্লেট')->formatStateUsing(fn ($state, Kitchen $k) => Order::banglaDigits((string) $k->platesPerDay())),
            ])
            ->recordActions([
                Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->url(fn (Kitchen $k) => self::tel($k->user?->phone)),
                Action::make('whatsapp')->label('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')->url(fn (Kitchen $k) => self::wa($k->user?->phone), shouldOpenInNewTab: true),
                RemarkActions::add(fn (Kitchen $k) => $k->user),
            ]);
    }

    private function customers(Table $table, DashboardData $data): Table
    {
        return $table
            ->query(fn () => $data->customerQuery($this->list, $this->zone(), $this->date(), $this->area)->with(['user', 'area', 'pairing.kitchen']))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('user.name')->label('গ্রাহক')->weight('semibold')->searchable()
                    ->description(fn (Customer $c) => $c->user?->phone)
                    ->url(fn (Customer $c) => Links::person($c->user)),
                TextColumn::make('area.name')->label('এলাকা'),
                TextColumn::make('pairing.kitchen.display_name')->label('গৃহিণী')->placeholder('—')
                    ->url(fn (Customer $c) => Links::kitchen($c->pairing?->kitchen_id)),
                TextColumn::make('status')->label('অবস্থা')->badge(),
            ])
            ->recordActions([
                Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->url(fn (Customer $c) => self::tel($c->user?->phone)),
                Action::make('whatsapp')->label('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')->url(fn (Customer $c) => self::wa($c->user?->phone), shouldOpenInNewTab: true),
                RemarkActions::add(fn (Customer $c) => $c->user),
            ]);
    }

    private function managers(Table $table, DashboardData $data): Table
    {
        $cash = app(Settlements::class)->shahidarCash()->mapWithKeys(fn ($r) => [$r['shahidar']->id => $r['cash']]);

        return $table
            ->query(fn () => $data->managerQuery($this->list, $this->zone(), $this->date(), $this->area)->with('shahidarAreas:id,name'))
            ->defaultSort('name')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('name')->label('এলাকা ম্যানেজার')->weight('semibold')->searchable()
                    ->description(fn (User $u) => $u->phone)
                    ->url(fn (User $u) => Links::shahidar($u->id)),
                TextColumn::make('areas')->label('এলাকা')->state(fn (User $u) => $u->shahidarAreas->pluck('name')->implode(', '))->wrap(),
                TextColumn::make('today')->label($this->day === 'yesterday' ? 'গতকাল বক্স' : 'আজ বক্স')
                    ->state(fn (User $u) => Order::banglaDigits((string) Order::where('shahidar_id', $u->id)->whereDate('service_date', $this->date())->whereNotIn('status', ['cancelled', 'failed'])->count())),
                TextColumn::make('cash')->label('হাতে টাকা')
                    ->state(fn (User $u) => '৳'.Order::banglaDigits(number_format(intdiv((int) ($cash[$u->id] ?? 0), 100))))
                    ->url(fn () => rescue(fn () => Money::getUrl(), null, false)),
            ])
            ->recordActions([
                Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->url(fn (User $u) => self::tel($u->phone)),
                Action::make('whatsapp')->label('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')->url(fn (User $u) => self::wa($u->phone), shouldOpenInNewTab: true),
                RemarkActions::add(fn (User $u) => $u),
            ]);
    }

    private function boxes(Table $table, DashboardData $data): Table
    {
        return $table
            ->query(fn () => $data->orderQuery($this->list, $this->zone(), $this->date(), $this->slot, $this->area)
                ->with(['kitchen.user', 'kitchen.area', 'customer.user', 'buyer', 'shahidar']))
            ->defaultSort('ready_at')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('seq')->label('বক্স')->weight('semibold')
                    ->state(fn (Order $o) => $o->code())
                    ->description(fn (Order $o) => $o->meal_slot->label().' · '.$o->status->getLabel())
                    ->url(fn (Order $o) => Links::order($o)),
                TextColumn::make('customer')->label('গ্রাহক')
                    ->state(fn (Order $o) => self::who($o)?->name)
                    ->description(fn (Order $o) => self::who($o)?->phone)
                    ->url(fn (Order $o) => Links::recipient($o)),
                TextColumn::make('kitchen.display_name')->label('গৃহিণী')
                    ->description(fn (Order $o) => $o->kitchen?->user?->phone.' · '.$o->kitchen?->area?->name)
                    ->url(fn (Order $o) => Links::kitchen($o->kitchen_id)),
                TextColumn::make('shahidar.name')->label('এলাকা ম্যানেজার')->placeholder($this->list === 'boxes_self' ? 'নিজে নেবেন' : '—')
                    ->description(fn (Order $o) => $o->shahidar?->phone)
                    ->url(fn (Order $o) => Links::shahidar($o->shahidar_id)),
                TextColumn::make('ready_at')->label('রেডি')->placeholder('—')
                    ->state(fn (Order $o) => $o->ready_at ? Order::banglaDigits((string) (int) $o->ready_at->diffInMinutes(now())).' মিনিট আগে' : null),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('callCustomer')->label('গ্রাহককে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Order $o) => self::tel(self::who($o)?->phone)),
                    Action::make('callCook')->label('গৃহিণীকে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Order $o) => self::tel($o->kitchen?->user?->phone)),
                    Action::make('callManager')->label('এলাকা ম্যানেজারকে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Order $o) => self::tel($o->shahidar?->phone))
                        ->visible(fn (Order $o) => $o->shahidar !== null),
                ])->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->button(),
                RemarkActions::add(fn (Order $o) => self::who($o), 'remarkCustomer'),
            ]);
    }
}
