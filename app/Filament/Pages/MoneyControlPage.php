<?php

namespace App\Filament\Pages;

use App\Enums\OrderStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\User;
use App\Services\Money\CashHandovers;
use App\Services\Money\MoneyControl;
use App\Services\Money\MoneyControlExport;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\Settlements;
use App\Support\BnDate;
use App\Support\MoneyProof;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * F222 (owner, 19 Dec): "টাকার নিয়ন্ত্রণ" — every box's money on one board: where it stands at each
 * step of customer → rider → Operation Head → Dawat → cook (and the rider's pay), one tap to move
 * a step forward or back (with a reason), any box's money edited (with what it changes and who
 * must be squared), many boxes at once, and the board as Excel.
 */
class MoneyControlPage extends Page implements HasTable
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;
    use InteractsWithTable;

    protected string $view = 'filament.pages.money-control';

    protected static ?string $slug = 'taka/control';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?string $navigationLabel = 'টাকার নিয়ন্ত্রণ';

    protected static ?string $title = 'টাকার নিয়ন্ত্রণ';

    protected static ?int $navigationSort = 1;

    /** Owner's decision: only admins change money here; others with the money page may look. */
    public static function canChange(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    /** Where the money stands now, all days. @return array<string, array{paisa: int, n: int, label: string, stage: string}> */
    public function stageTotals(): array
    {
        $delivered = Order::where('status', OrderStatus::Delivered);
        $customerDue = (clone $delivered)->whereNull('paid_at')->whereNull('bill_id')->where('payment_method', 'cash')
            ->whereDoesntHave('customer', fn (Builder $q) => $q->whereIn('billing', ['weekly', 'monthly']))->get();
        $billed = (clone $delivered)->whereNull('paid_at')->whereNotNull('bill_id')->get();
        $held = Order::whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->where('payment_method', 'cash')->with('handover')->get();
        [$ops, $rider] = $held->partition(fn (Order $o) => (bool) $o->handover?->confirmed_at);
        $cookDue = (int) collect(app(Settlements::class)->cooksDue())->sum('payable');
        $payDue = (int) ShahidarPay::owed()->sum('owed');
        $adj = (int) MoneyAdjustment::open()->sum('amount_paisa');
        $sum = fn ($c) => (int) $c->sum(fn (Order $o) => $o->totalPaisa());

        return [
            'customer' => ['label' => 'গ্রাহকের কাছে বাকি', 'paisa' => $sum($customerDue), 'n' => $customerDue->count(), 'stage' => 'customer_due'],
            'billed' => ['label' => 'বিলে আছে', 'paisa' => $sum($billed), 'n' => $billed->count(), 'stage' => 'billed'],
            'rider' => ['label' => 'রাইডারের হাতে', 'paisa' => $sum($rider), 'n' => $rider->count(), 'stage' => 'rider'],
            'ops' => ['label' => 'অপারেশন হেডের হাতে', 'paisa' => $sum($ops), 'n' => $ops->count(), 'stage' => 'ops'],
            'cook' => ['label' => 'গৃহিণীদের পাওনা', 'paisa' => $cookDue, 'n' => 0, 'stage' => 'cook_due'],
            'pay' => ['label' => 'পারিশ্রমিক বাকি', 'paisa' => $payDue, 'n' => 0, 'stage' => 'pay_due'],
            'adjust' => ['label' => 'সমন্বয় বাকি', 'paisa' => $adj, 'n' => MoneyAdjustment::open()->count(), 'stage' => ''],
        ];
    }

    /** @return EloquentCollection<int, MoneyAdjustment> */
    public function openAdjustments(): EloquentCollection
    {
        return MoneyAdjustment::open()->latest('id')->limit(50)->get();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Order::query()->whereIn('status', [OrderStatus::Delivered, OrderStatus::Failed])
                ->with(['customer.user', 'buyer', 'kitchen', 'shahidar', 'collector', 'handover', 'cookSettlement']))
            ->defaultSort('service_date', 'desc')
            ->paginated([25, 50, 100, 200])
            ->columns([
                TextColumn::make('service_date')->label('দিন')->sortable()
                    ->formatStateUsing(fn ($state, Order $o) => BnDate::day($state).' · '.$o->meal_slot->label())
                    ->description(fn (Order $o) => 'বক্স '.$o->code().($o->status === OrderStatus::Failed ? ' · পৌঁছায়নি' : '')),
                TextColumn::make('customer_name')->label('গ্রাহক')->state(fn (Order $o) => $o->recipient()?->name ?: 'গ্রাহক')
                    ->description(fn (Order $o) => $o->recipient()?->phone)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->whereHas('customer.user', fn (Builder $u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->orWhereHas('kitchen', fn (Builder $k) => $k->where('display_name', 'like', "%{$search}%"))
                        ->orWhereHas('shahidar', fn (Builder $u) => $u->where('name', 'like', "%{$search}%"))
                        ->orWhere('seq', ltrim(preg_replace('/\D/', '', $search), '0') ?: -1))),
                TextColumn::make('kitchen.display_name')->label('গৃহিণী'),
                TextColumn::make('shahidar.name')->label('রাইডার'),
                TextColumn::make('total')->label('দাম')->state(fn (Order $o) => $o->totalPaisa())
                    ->formatStateUsing(fn (Order $o) => new HtmlString(($o->offerOffPaisa() ? '<s style="color:#b91c1c">'.e(BnDate::taka($o->totalPaisa() + $o->offerOffPaisa())).'</s> ' : '').e(BnDate::taka($o->totalPaisa())))),
                $this->stepColumn('customer', 'গ্রাহক'),
                $this->stepColumn('cash', 'নগদ কোথায়'),
                $this->stepColumn('cook', 'গৃহিণী'),
                $this->stepColumn('rider_pay', 'পারিশ্রমিক'),
            ])
            ->filters([
                Filter::make('days')->schema([
                    DatePicker::make('from')->label('থেকে')->native(false)->default(now('Asia/Dhaka')->subDays(6)->toDateString()),
                    DatePicker::make('to')->label('পর্যন্ত')->native(false)->default(now('Asia/Dhaka')->toDateString()),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('service_date', '>=', $v))
                    ->when($data['to'] ?? null, fn ($q, $v) => $q->whereDate('service_date', '<=', $v)))
                    ->indicateUsing(fn (array $data) => ($data['from'] ?? null) ? BnDate::day($data['from']).' – '.BnDate::day($data['to'] ?? now('Asia/Dhaka')) : null),
                SelectFilter::make('stage')->label('কোথায় আটকে আছে')->options([
                    'customer_due' => 'গ্রাহক দেননি', 'billed' => 'বিলে', 'rider' => 'রাইডারের হাতে', 'ops' => 'অপারেশন হেডের হাতে',
                    'cook_due' => 'গৃহিণীকে দেওয়া হয়নি', 'cook_disputed' => 'গৃহিণী বলছেন পাননি', 'pay_due' => 'রাইডারের পারিশ্রমিক বাকি',
                ])->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                    'customer_due' => $query->where('status', OrderStatus::Delivered)->whereNull('paid_at')->whereNull('bill_id')->where('payment_method', 'cash'),
                    'billed' => $query->whereNull('paid_at')->whereNotNull('bill_id'),
                    'rider' => $query->whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->where('payment_method', 'cash')
                        ->where(fn ($q) => $query->whereNull('handover_id')->orWhereHas('handover', fn ($h) => $h->whereNull('confirmed_at'))),
                    'ops' => $query->whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->whereHas('handover', fn ($h) => $h->whereNotNull('confirmed_at')),
                    'cook_due' => $query->whereNull('cook_settlement_id')->where('payment_method', '!=', 'cash_to_cook'),
                    'cook_disputed' => $query->whereHas('cookSettlement', fn ($s) => $s->whereNotNull('cook_disputed_at')->whereNull('cook_confirmed_at')),
                    'pay_due' => $query->where('status', OrderStatus::Delivered)->where('shahidar_fee_paisa', '>', 0)->whereNull('shahidar_pay_settlement_id'),
                    default => $query,
                }),
                SelectFilter::make('kitchen_id')->label('গৃহিণী')->options(fn () => Kitchen::orderBy('display_name')->pluck('display_name', 'id'))->searchable(),
                SelectFilter::make('shahidar_id')->label('রাইডার')->options(fn () => User::role(Roles::SHAHIDAR)->orderBy('name')->pluck('name', 'id'))->searchable(),
            ])
            ->recordActions([$this->editAction()])
            ->toolbarActions([
                $this->bulkMove('customer', 'paid', 'গ্রাহক দিয়েছেন'),
                $this->bulkMove('cash', 'dawat', 'দাওয়াত পেয়েছে'),
                $this->bulkMove('cook', 'paid', 'গৃহিণীকে দিয়েছি'),
                $this->bulkMove('rider_pay', 'paid', 'পারিশ্রমিক দিয়েছি'),
                Action::make('excel')->label('এক্সেল')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                    ->action(fn () => $this->excel()),
            ]);
    }

    private function stepColumn(string $step, string $label): TextColumn
    {
        return TextColumn::make('step_'.$step)->label($label)
            ->state(fn (Order $o) => MoneyControl::stages($o)[$step]['label'])
            ->badge()->color(fn (Order $o) => MoneyControl::stages($o)[$step]['color'])
            ->action($this->moveAction($step));
    }

    private function moveAction(string $step): Action
    {
        return Action::make('move_'.$step)
            ->modalHeading(fn (Order $o) => MoneyControl::STEPS[$step].' · বক্স '.$o->code())
            ->modalDescription(fn (Order $o) => 'এখন: '.MoneyControl::stages($o)[$step]['label'].'. '.implode(' ', MoneyControl::undoes($o, $step, 'due')))
            ->disabled(fn (Order $o) => ! self::canChange() || MoneyControl::moves($o, $step) === [])
            ->schema(fn (Order $o) => $this->moveFields(MoneyControl::moves($o, $step), $step, $o))
            ->action(function (Order $o, array $data) use ($step) {
                $this->run(fn () => app(MoneyControl::class)->move(collect([$o]), $step, $data['to'], auth()->user(), $data));
            });
    }

    private function moveFields(array $moves, string $step, ?Order $o = null): array
    {
        $forwardMoney = ['customer' => 'paid', 'cash' => 'dawat', 'cook' => 'paid', 'rider_pay' => 'paid'];

        return [
            Select::make('to')->label('কী করবেন')->options($moves)->default(array_key_first($moves))->required()->native(false)->live(),
            Select::make('collector_id')->label('কে টাকা নিলেন')->native(false)->searchable()
                ->options(fn () => User::role([Roles::SHAHIDAR, Roles::ADMIN, CashHandovers::HEAD_ROLE])->orderBy('name')->pluck('name', 'id'))
                ->default($o?->shahidar_id)->helperText('অ্যাডমিন বাছলে টাকা সরাসরি দাওয়াতের ক্যাশবাক্সে যাবে।')
                ->visible(fn ($get) => $step === 'customer' && $get('to') === 'paid'),
            ...collect(MoneyProof::fields())->map(fn ($f) => $f->visible(fn ($get) => $get('to') === ($forwardMoney[$step] ?? null)
                && ! ($step === 'customer' && ! User::find($get('collector_id'))?->isAdmin())))->all(),
            Textarea::make('reason')->label('কারণ')->rows(2)->maxLength(255)
                ->required(fn ($get) => in_array($get('to'), ['due', 'rider'], true))
                ->helperText('উল্টালে কারণ লিখতেই হবে; ইতিহাসে থাকবে।'),
        ];
    }

    private function bulkMove(string $step, string $to, string $label): BulkAction
    {
        return BulkAction::make('bulk_'.$step)->label($label)->color('primary')->visible(fn () => self::canChange())
            ->schema(fn () => $this->moveFields([$to => $label], $step))
            ->deselectRecordsAfterCompletion()
            ->action(function (EloquentCollection $records, array $data) use ($step, $to) {
                $this->run(fn () => app(MoneyControl::class)->move($records, $step, $to, auth()->user(), $data + ['to' => $to]));
            });
    }

    private function editAction(): Action
    {
        return Action::make('edit')->label('এডিট')->icon(Heroicon::OutlinedPencilSquare)->iconButton()
            ->visible(fn () => self::canChange())
            ->modalHeading(fn (Order $o) => 'বক্স '.$o->code().'-এর টাকা')
            ->modalDescription('কাউকে টাকা দেওয়া হয়ে গিয়ে থাকলে আগের লেনদেন বদলাবে না — তফাতটা "সমন্বয়" হয়ে পরের বার যোগ বা বাদ হবে।')
            ->fillForm(fn (Order $o) => collect(MoneyControl::EDITABLE)->mapWithKeys(fn ($l, $k) => [$k => $k === 'plates' ? (int) $o->plates : round(((int) $o->{$k}) / 100, 2)])->all() + ['status' => $o->status->value])
            ->schema(fn () => [
                ...collect(MoneyControl::EDITABLE)->map(fn ($l, $k) => TextInput::make($k)->label($l.($k === 'plates' ? '' : ' (৳)'))->numeric()->required())->values()->all(),
                Select::make('status')->label('অবস্থা')->options([OrderStatus::Delivered->value => OrderStatus::Delivered->label(), OrderStatus::Failed->value => OrderStatus::Failed->label()])->native(false),
                Textarea::make('reason')->label('কেন বদলাচ্ছেন')->required()->rows(2)->maxLength(255),
            ])
            ->action(function (Order $o, array $data) {
                $changes = collect(MoneyControl::EDITABLE)->keys()->mapWithKeys(fn ($k) => [$k => $k === 'plates' ? max(1, (int) $data[$k]) : (int) round(((float) $data[$k]) * 100)])->all() + ['status' => $data['status']];
                $p = app(MoneyControl::class)->preview($o, $changes);
                $this->run(fn () => app(MoneyControl::class)->edit($o, $changes, $data['reason'], auth()->user()),
                    'বদলানো হয়েছে। গ্রাহক '.BnDate::taka($p['before']['customer']).' → '.BnDate::taka($p['after']['customer'])
                    .', গৃহিণী '.BnDate::taka($p['before']['cook']).' → '.BnDate::taka($p['after']['cook'])
                    .collect($p['adjustments'])->map(fn ($a) => '; সমন্বয় '.$a['who'].' '.($a['amount'] < 0 ? '− ' : '+ ').BnDate::taka(abs($a['amount'])))->implode(''));
            });
    }

    /** Square an open adjustment by hand (from the list above the table). */
    public function settleAdjustmentAction(): Action
    {
        return Action::make('settleAdjustment')->label('মিটিয়েছি')->color('success')->visible(fn () => self::canChange())
            ->schema([...MoneyProof::fields(), Textarea::make('reason')->label('নোট')->rows(2)->maxLength(255)])
            ->action(function (array $arguments, array $data) {
                app(MoneyControl::class)->settleAdjustment(MoneyAdjustment::findOrFail($arguments['id']), auth()->user(), $data);
                Notification::make()->title('সমন্বয় মিটেছে')->success()->send();
            });
    }

    private function run(callable $fn, string $ok = 'হয়ে গেছে'): void
    {
        try {
            $fn();
            Notification::make()->title($ok)->success()->send();
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
        }
    }

    public function excel(): BinaryFileResponse
    {
        $rows = $this->getFilteredSortedTableQuery()->with(['customer.user', 'buyer', 'kitchen', 'shahidar', 'collector', 'handover', 'cookSettlement', 'shahidarSettlement', 'shahidarPaySettlement'])->limit(5000)->get();
        $path = tempnam(sys_get_temp_dir(), 'taka').'.xlsx';
        MoneyControlExport::write($rows, $path);

        return response()->download($path, 'dawat-taka-'.now('Asia/Dhaka')->format('Y-m-d-His').'.xlsx')->deleteFileAfterSend();
    }
}
