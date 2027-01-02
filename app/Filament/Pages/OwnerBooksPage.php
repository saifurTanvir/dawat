<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Models\Order;
use App\Models\OwnerBookEntry;
use App\Support\BnDate;
use App\Support\OwnerBooks;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * F267 (owner, 2 Jan 2027): "মালিকের হিসাব খাতা" — the owner's own income and expenses, and his
 * month-by-month plan, moved here from his Google Sheet. Only he opens it (App\Support\OwnerBooks).
 */
class OwnerBooksPage extends Page implements HasTable
{
    use InAdminMenu;
    use InteractsWithTable;

    protected string $view = 'filament.pages.owner-books';

    protected static ?string $slug = 'taka/owner-books';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    protected static ?string $navigationLabel = 'মালিকের হিসাব খাতা';

    protected static ?string $title = 'মালিকের হিসাব খাতা';

    /** Budget rows as typed: list of ['category' => name, 'cells' => [Y-m => taka]]. */
    public array $plan = [];

    public string $newCategory = '';

    public static function canAccess(): bool
    {
        return OwnerBooks::allows();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return OwnerBooks::allows();
    }

    public function mount(): void
    {
        $this->loadPlan();
    }

    private function loadPlan(): void
    {
        $b = OwnerBooks::budget();
        $this->plan = [];
        foreach ($b['categories'] as $c) {
            $cells = [];
            foreach ($b['months'] as $m) {
                $p = $b['plan'][$c][$m] ?? null;
                $cells[$m] = $p === null ? '' : (string) intdiv($p, 100);
            }
            $this->plan[] = ['category' => $c, 'cells' => $cells];
        }
    }

    /** @return array<int, string> every month on the grid, saved or only added here */
    private function months(): array
    {
        $months = OwnerBooks::budget()['months'];
        foreach ($this->plan as $row) {
            $months = array_merge($months, array_keys((array) ($row['cells'] ?? [])));
        }
        $months = array_values(array_unique(array_filter($months, fn ($m) => is_string($m) && preg_match('/^\d{4}-\d{2}$/', $m))));
        sort($months);

        return $months;
    }

    protected function getViewData(): array
    {
        $s = OwnerBooks::summary();
        $s['budget']['months'] = $this->months();

        return ['s' => $s];
    }

    public function saveBudget(): void
    {
        abort_unless(OwnerBooks::allows(), 403);
        foreach ($this->plan as $row) {
            $category = trim((string) ($row['category'] ?? ''));
            if ($category === '') {
                continue;
            }
            foreach ((array) ($row['cells'] ?? []) as $month => $taka) {
                if (! preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
                    continue;
                }
                OwnerBooks::plan((string) $month, $category, trim((string) $taka) === '' ? null : OwnerBooks::paisa((string) $taka));
            }
        }
        $months = $this->months();
        $this->loadPlan();
        foreach ($this->plan as $i => $row) { // months added but left empty stay on the grid
            foreach ($months as $m) {
                $this->plan[$i]['cells'][$m] ??= '';
            }
        }
        Notification::make()->title('বাজেট রাখা হয়েছে')->success()->send();
    }

    public function addMonth(): void
    {
        $months = $this->months();
        $next = Carbon::createFromFormat('!Y-m', end($months) ?: now('Asia/Dhaka')->format('Y-m'))->addMonth()->format('Y-m');
        if ($this->plan === []) {
            $this->plan[] = ['category' => 'অন্যান্য', 'cells' => []];
        }
        foreach ($this->plan as $i => $row) {
            $this->plan[$i]['cells'][$next] = '';
        }
    }

    public function addCategory(): void
    {
        $name = mb_substr(trim($this->newCategory), 0, 60);
        if ($name === '' || collect($this->plan)->contains(fn ($r) => ($r['category'] ?? null) === $name)) {
            return;
        }
        $this->plan[] = ['category' => $name, 'cells' => array_fill_keys($this->months(), '')];
        $this->newCategory = '';
    }

    /** @return array<int, Component|Field> */
    private function entryFields(?string $type = null): array
    {
        return array_values(array_filter([
            DatePicker::make('on')->label('তারিখ')->default(now('Asia/Dhaka')->toDateString())->required()->native(false),
            $type === null ? Select::make('type')->label('ধরন')->options(OwnerBookEntry::TYPES)->required()->native(false) : null,
            TextInput::make('category')->label('খাত')->required()->maxLength(60)->datalist(OwnerBooks::categoryNames())
                ->placeholder('যেমন: মার্কেটিং, প্যাকেজিং, টেক/হোস্টিং'),
            TextInput::make('description')->label('বিবরণ')->required()->maxLength(200),
            TextInput::make('taka')->label('টাকা (৳)')->numeric()->minValue(0)->maxValue(100000000)->required(),
            TextInput::make('note')->label('নোট')->maxLength(300),
        ]));
    }

    private function entryAction(string $type, string $label, string $color): Action
    {
        return Action::make($type)->label($label)->color($color)
            ->schema($this->entryFields($type))
            ->action(function (array $data) use ($type) {
                abort_unless(OwnerBooks::allows(), 403);
                OwnerBookEntry::create([
                    'on' => $data['on'], 'type' => $type, 'category' => trim($data['category']), 'description' => trim($data['description']),
                    'amount_paisa' => OwnerBooks::paisa($data['taka']), 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                ]);
                Notification::make()->title('লেখা হয়েছে')->success()->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->entryAction('expense', 'খরচ লিখুন', 'danger'),
            $this->entryAction('income', 'আয় লিখুন', 'success'),
            Action::make('paste')->label('শিট থেকে বসান')->color('gray')->icon(Heroicon::OutlinedClipboardDocument)
                ->modalDescription('Google Sheet-এ সারিগুলো বেছে কপি করে এখানে পেস্ট করুন — কলাম: তারিখ, ধরন (আয়/খরচ), খাত, বিবরণ, টাকা, নোট। যে সারি আগেই আছে সেটা আবার বসবে না।')
                ->schema([Textarea::make('rows')->label('সারিগুলো')->rows(12)->required()])
                ->action(function (array $data) {
                    abort_unless(OwnerBooks::allows(), 403);
                    $r = OwnerBooks::paste($data['rows']);
                    $n = fn (int $x) => Order::banglaDigits((string) $x);
                    Notification::make()->title($n($r['added']).'টা নতুন লাইন বসেছে')
                        ->body(($r['same'] ? $n($r['same']).'টা আগেই ছিল। ' : '').($r['skipped'] ? 'বোঝা যায়নি এমন সারি: '.$n(count($r['skipped'])).'টা (সারি '.implode(', ', array_map($n, $r['skipped'])).')' : ''))
                        ->success()->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $tk = fn (?int $p) => $p === null ? '' : BnDate::taka($p);

        return $table
            ->query(fn () => OwnerBookEntry::query())
            ->defaultSort('on', 'desc')
            ->columns([
                TextColumn::make('on')->label('তারিখ')->formatStateUsing(fn ($state) => BnDate::day($state))->sortable(),
                TextColumn::make('type')->label('ধরন')->badge()
                    ->formatStateUsing(fn (string $state) => OwnerBookEntry::TYPES[$state] ?? $state)
                    ->color(fn (string $state) => $state === 'income' ? 'success' : 'danger'),
                TextColumn::make('category')->label('খাত')->searchable()->sortable(),
                TextColumn::make('description')->label('বিবরণ')->searchable()->wrap(),
                TextColumn::make('amount_paisa')->label('টাকা')->formatStateUsing(fn ($state) => $tk((int) $state))->alignEnd()->sortable(),
                TextColumn::make('note')->label('নোট')->wrap()->color('gray')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->label('ধরন')->options(OwnerBookEntry::TYPES),
                SelectFilter::make('category')->label('খাত')->options(fn () => array_combine(OwnerBooks::categoryNames(), OwnerBooks::categoryNames()) ?: []),
                SelectFilter::make('month')->label('মাস')
                    ->options(fn () => OwnerBookEntry::query()->get(['on'])->toBase()->map(fn ($e) => $e->on->format('Y-m'))->unique()->sortDesc()
                        ->mapWithKeys(fn ($m) => [$m => OwnerBooks::monthName($m)])->all())
                    ->query(fn (Builder $q, array $data) => filled($data['value'] ?? null)
                        ? $q->whereBetween('on', [Carbon::createFromFormat('!Y-m', $data['value'])->startOfMonth()->toDateString(), Carbon::createFromFormat('!Y-m', $data['value'])->endOfMonth()->toDateString()])
                        : $q),
            ])
            ->recordActions([
                EditAction::make()
                    ->schema($this->entryFields())
                    ->fillForm(fn (OwnerBookEntry $r) => ['on' => $r->on->toDateString(), 'type' => $r->type, 'category' => $r->category,
                        'description' => $r->description, 'taka' => $r->amount_paisa / 100, 'note' => $r->note])
                    ->using(function (OwnerBookEntry $r, array $data) {
                        abort_unless(OwnerBooks::allows(), 403);
                        $r->update(['on' => $data['on'], 'type' => $data['type'], 'category' => trim($data['category']), 'description' => trim($data['description']),
                            'amount_paisa' => OwnerBooks::paisa($data['taka']), 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null]);

                        return $r;
                    }),
                DeleteAction::make()->before(fn () => abort_unless(OwnerBooks::allows(), 403)),
            ])
            ->paginated([25, 50, 100]);
    }
}
