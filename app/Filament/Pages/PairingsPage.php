<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\Links;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Pairing;
use App\Models\User;
use App\Services\Admin\DashboardData;
use App\Support\AdminFeatures;
use App\Support\PhoneNumber;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * F161 (owner, 7 Dec): every customer–cook pair in one place — who cooks for whom,
 * with the area manager — and the customers still without a cook. The dashboard's
 * "জুটি" card opens this page.
 */
class PairingsPage extends Page implements HasTable
{
    use InAdminMenu; // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use InteractsWithTable;

    protected string $view = 'filament.pages.pairings';

    protected static ?string $slug = 'pairings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static ?string $navigationLabel = 'গ্রাহক–গৃহিণী জুটি';

    protected static ?string $title = 'গ্রাহক–গৃহিণী জুটি';

    // Owner, 8 Dec: the first link in the menu, above every group.
    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = -3;

    /** "paired" or "unpaired" */
    #[Url]
    public string $tab = 'paired';

    #[Url]
    public ?string $zone = null;

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class); // F178: its own line in staff roles (with customers)
    }

    public static function link(string $tab = 'paired', ?int $zone = null): ?string
    {
        return static::canAccess() ? static::getUrl(array_filter(['tab' => $tab === 'unpaired' ? 'unpaired' : null, 'zone' => $zone], fn ($v) => $v !== null)) : null;
    }

    public function getSubheading(): ?string
    {
        $c = app(DashboardData::class)->pairCounts($this->zone());
        $bn = fn ($n) => Order::banglaDigits((string) $n);

        return $bn($c['pairs']).'টা জুটি · '.$bn($c['cooks']).' জন গৃহিণী খাবার দিচ্ছেন · '.$bn($c['unpaired']).' জন গ্রাহকের এখনো গৃহিণী নেই'
            .($this->zone() !== null ? ' — '.DashboardData::zones()[$this->zone()] : '');
    }

    public function counts(): array
    {
        return app(DashboardData::class)->pairCounts($this->zone());
    }

    public function updatedTab(): void
    {
        $this->resetTable();
    }

    public function updatedZone(): void
    {
        $this->resetTable();
    }

    private function zone(): ?int
    {
        return is_numeric($this->zone) && array_key_exists((int) $this->zone, DashboardData::zones()) ? (int) $this->zone : null;
    }

    private static function tel(?string $phone): ?string
    {
        return $phone ? 'tel:+'.PhoneNumber::international($phone) : null;
    }

    /** Phone, area, office — and on a pair, the cook and area manager (all a phone shows). */
    private static function customerLine(Customer $c, bool $paired): HtmlString
    {
        $line = e(collect([$c->user?->phone, $c->area?->name, $c->company?->name])->filter()->implode(' · '));
        if ($paired && $c->pairing) {
            $cook = e($c->pairing->kitchen?->display_name ?? '—');
            $url = Links::kitchen($c->pairing->kitchen_id);
            $line .= '<br><span style="font-weight: 600">🍲 '.($url ? '<a href="'.e($url).'" style="text-decoration: underline">'.$cook.'</a>' : $cook).'</span>'
                .($c->pairing->shahidar ? ' · 🛵 '.e($c->pairing->shahidar->name) : '')
                .(($d = self::distance($c)) ? ' · '.e($d) : '');
        }

        return new HtmlString($line);
    }

    /** F165 (owner, 8 Dec): the cook's details right here, as the customer's are. */
    private static function cookDetailsAction(): Action
    {
        return Action::make('cookDetails')
            ->label('গৃহিণী')
            ->icon(Heroicon::OutlinedUser)
            ->color('gray')
            ->visible(fn (Customer $c) => $c->pairing?->kitchen !== null)
            ->slideOver()
            ->modalHeading(fn (Customer $c) => $c->pairing->kitchen->display_name)
            ->modalDescription(fn (Customer $c) => 'যিনি '.($c->user?->name ?? 'এই গ্রাহক').'-কে খাবার দেন')
            ->modalContent(fn (Customer $c) => self::cookCard($c->pairing->kitchen))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('বন্ধ করুন')
            ->extraModalFooterActions(fn (Customer $c) => [
                Action::make('openCook')->label('গৃহিণীর পুরো পাতা')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(Links::kitchen($c->pairing->kitchen_id)),
            ]);
    }

    private static function cookCard(Kitchen $k): HtmlString
    {
        $k->loadMissing(['user', 'area', 'phones']);
        $bn = fn ($n) => Order::banglaDigits((string) $n);
        $customers = Customer::query()->whereHas('pairings', fn ($p) => $p->whereNull('ended_at')->where('kitchen_id', $k->id))
            ->with(['user:id,name,phone', 'area:id,name'])->get();
        $managers = User::query()->whereIn('id', Pairing::open()->where('kitchen_id', $k->id)->select('shahidar_id'))->get(['id', 'name', 'phone']);
        $tel = fn (?string $p) => $p ? '<a href="tel:+'.e(PhoneNumber::international($p)).'" style="text-decoration: underline">'.e($p).'</a>' : '—';
        $row = fn (string $label, string $html) => '<div style="display: flex; gap: 12px; padding: 7px 0; border-top: 1px solid rgba(128,128,128,.2)"><div style="min-width: 7.5rem; opacity: .7">'.e($label).'</div><div style="flex: 1">'.$html.'</div></div>';

        $html = $row('নাম', e($k->user?->name ?? '—'))
            .$row('মোবাইল', $tel($k->user?->phone))
            .$row('আরও নম্বর', $k->phones->isEmpty() ? '—' : $k->phones->map(fn ($p) => $tel($p->phone).($p->note ? ' ('.e($p->note).')' : '').' · '.e(collect([$p->whatsapp ? 'WhatsApp' : null, $p->calls ? 'কল' : null])->filter()->implode(', ')))->implode('<br>'))
            .$row('অবস্থা', e($k->status?->getLabel() ?? (string) $k->status?->value))
            .$row('এলাকা', e($k->area?->name ?? '—'))
            .$row('বাসার ঠিকানা', e($k->pickup_address ?: '—'))
            .$row('দিনে প্লেট', $bn($k->platesPerDay()).' (প্রতি বেলা)')
            .$row('এলাকা ম্যানেজার', $managers->isEmpty() ? '—' : $managers->map(fn ($m) => e($m->name).' · '.$tel($m->phone))->implode('<br>'))
            .$row('নিয়মিত গ্রাহক ('.$bn($customers->count()).')', $customers->map(fn (Customer $c) => e($c->user?->name ?? '—').' <span style="opacity: .7">· '.e($c->area?->name ?? '').'</span>')->implode('<br>') ?: '—');

        return new HtmlString('<div style="font-size: .9rem">'.$html.'</div>');
    }

    /** Rounded distance between her home and the cook's — admin only, never coordinates. */
    private static function distance(Customer $c): ?string
    {
        $from = $c->location ?? $c->area?->center;
        $to = $c->pairing?->kitchen?->location;
        if (! $from || ! $to) {
            return null;
        }
        $km = round($from->distanceTo($to) / 1000, 1);

        return Order::banglaDigits(number_format($km, 1)).' কিমি';
    }

    public function table(Table $table): Table
    {
        $paired = $this->tab !== 'unpaired';
        $data = app(DashboardData::class);

        $table = $table
            ->query(fn () => $data->pairsQuery($this->tab, $this->zone())
                ->with(['user', 'area', 'company', 'pairing.kitchen.user', 'pairing.kitchen.area', 'pairing.shahidar']))
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->filters([
                SelectFilter::make('area_id')->label('গ্রাহকের এলাকা')->searchable()
                    ->options(fn () => Area::query()->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('kitchen')->label('গৃহিণী')->searchable()->visible($paired)
                    ->options(fn () => Kitchen::query()->whereIn('id', Pairing::open()->select('kitchen_id'))->orderBy('display_name')->pluck('display_name', 'id'))
                    ->query(fn (Builder $q, array $state) => filled($state['value'] ?? null)
                        ? $q->whereHas('pairings', fn ($p) => $p->whereNull('ended_at')->where('kitchen_id', $state['value'])) : $q),
                SelectFilter::make('shahidar')->label('এলাকা ম্যানেজার')->searchable()->visible($paired)
                    ->options(fn () => User::role(Roles::SHAHIDAR)->orderBy('name')->pluck('name', 'id'))
                    ->query(fn (Builder $q, array $state) => filled($state['value'] ?? null)
                        ? $q->whereHas('pairings', fn ($p) => $p->whereNull('ended_at')->where('shahidar_id', $state['value'])) : $q),
            ])
            ->searchable()
            ->emptyStateHeading($paired ? 'কোনো জুটি নেই' : 'সব গ্রাহকের গৃহিণী আছে')
            ->emptyStateIcon($paired ? Heroicon::OutlinedLink : Heroicon::OutlinedCheckCircle);

        $customer = TextColumn::make('user.name')->wrap()->label('গ্রাহক')->weight('semibold')
            ->searchable(query: fn (Builder $q, string $search) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', '%'.(PhoneNumber::normalize($search) ?? $search).'%')))
            ->description(fn (Customer $c) => self::customerLine($c, $paired))
            ->url(fn (Customer $c) => CustomerResource::getUrl('view', ['record' => $c]));
        $meals = TextColumn::make('meals')->label('খাবার')->state(fn (Customer $c) => $c->bookingSummary())->wrap()->visibleFrom($paired ? 'md' : null);

        if (! $paired) {
            return $table
                ->defaultSort('created_at')
                ->columns([
                    $customer,
                    $meals,
                    TextColumn::make('status')->label('অবস্থা')->badge(),
                    TextColumn::make('created_at')->label('যোগ হয়েছেন')
                        ->formatStateUsing(fn ($state) => Order::banglaDigits((string) (int) $state->diffInDays(now())).' দিন আগে'),
                ])
                ->recordActions([
                    CustomerResource::pairAction(),
                    Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('gray')->url(fn (Customer $c) => self::tel($c->user?->phone)),
                ]);
        }

        return $table
            ->defaultSort('area_id')
            ->groups([
                Group::make('pairing.kitchen.display_name')->label('গৃহিণী')->collapsible(),
                Group::make('pairing.shahidar.name')->label('এলাকা ম্যানেজার')->collapsible(),
            ])
            ->columns([
                $customer,
                TextColumn::make('pairing.kitchen.display_name')->label('গৃহিণী')->weight('semibold')->visibleFrom('md')
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereHas('pairings', fn ($p) => $p->whereNull('ended_at')->whereHas('kitchen', fn ($k) => $k->where('display_name', 'like', "%{$search}%"))))
                    ->description(fn (Customer $c) => collect([$c->pairing?->kitchen?->user?->phone, $c->pairing?->kitchen?->area?->name])->filter()->implode(' · '))
                    ->url(fn (Customer $c) => Links::kitchen($c->pairing?->kitchen_id)),
                TextColumn::make('pairing.shahidar.name')->label('এলাকা ম্যানেজার')->placeholder('—')->visibleFrom('md')
                    ->description(fn (Customer $c) => $c->pairing?->shahidar?->phone)
                    ->url(fn (Customer $c) => Links::shahidar($c->pairing?->shahidar_id)),
                $meals,
                TextColumn::make('distance')->label('দূরত্ব')->visibleFrom('md')->state(fn (Customer $c) => self::distance($c))->placeholder('—'),
                TextColumn::make('pairing.started_at')->label('জুটি কবে থেকে')
                    ->formatStateUsing(fn ($state) => $state ? Order::banglaDigits($state->timezone('Asia/Dhaka')->format('j')).' '.DashboardData::monthName($state).' '.Order::banglaDigits($state->timezone('Asia/Dhaka')->format('Y')) : null),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('callCustomer')->label('গ্রাহককে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Customer $c) => self::tel($c->user?->phone)),
                    Action::make('callCook')->label('গৃহিণীকে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Customer $c) => self::tel($c->pairing?->kitchen?->user?->phone)),
                    Action::make('callManager')->label('এলাকা ম্যানেজারকে কল')->icon(Heroicon::OutlinedPhone)->url(fn (Customer $c) => self::tel($c->pairing?->shahidar?->phone)),
                ])->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')->button(),
                self::cookDetailsAction(),
                CustomerResource::pairAction(),
            ]);
    }
}
