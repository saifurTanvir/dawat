<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\ActivityLog;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * F222: every change to money — who, when, what was before and after, and why. Money records are
 * never deleted; a mistake is undone by a new line, so this list is the whole story.
 */
class MoneyHistoryPage extends Page implements HasTable
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;
    use InteractsWithTable;

    /** Things whose changes are money. */
    public const SUBJECTS = [
        'Order' => 'বক্স', 'Settlement' => 'লেনদেন', 'Bill' => 'বিল', 'BillPayment' => 'বিলের টাকা',
        'CashEntry' => 'ক্যাশবাক্স', 'CashHandover' => 'হাতবদল', 'MoneyAdjustment' => 'সমন্বয়', 'MoneyClose' => 'হিসাব বন্ধ',
    ];

    /** Order fields that are money (other box changes — address, time — stay out of this list). */
    private const ORDER_MONEY = ['paid_at', 'collected_by', 'bill_id', 'shahidar_settlement_id', 'cook_settlement_id', 'shahidar_pay_settlement_id', 'handover_id',
        'food_paisa', 'delivery_fee_paisa', 'box_customer_paisa', 'flat_paisa', 'offer_paisa', 'receiver_paisa', 'platform_fee_paisa', 'cook_offer_paisa',
        'cook_delivery_paisa', 'box_cook_paisa', 'shahidar_fee_paisa', 'ops_head_fee_paisa', 'plates', 'payment_method'];

    protected string $view = 'filament.pages.money-history';

    protected static ?string $slug = 'taka/history';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'ইতিহাস';

    protected static ?string $title = 'টাকার ইতিহাস';

    protected static ?int $navigationSort = 6;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => ActivityLog::query()->whereIn('event', ['created', 'updated', 'deleted'])
                ->whereIn('subject_type', array_keys(self::SUBJECTS))
                ->where(fn ($q) => $q->where('subject_type', '!=', 'Order')->orWhere(function ($q) {
                    foreach (self::ORDER_MONEY as $f) {
                        $q->orWhereRaw('JSON_CONTAINS_PATH(`changes`, "one", ?)', ['$.'.$f]);
                    }
                })))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('created_at')->label('কখন')->dateTime('d M, h:i A', 'Asia/Dhaka'),
                TextColumn::make('who')->label('কে')->description(fn (ActivityLog $r) => $r->role)->searchable(),
                TextColumn::make('subject_type')->label('কী')->badge()->color('gray')
                    ->formatStateUsing(fn (string $state, ActivityLog $r) => (self::SUBJECTS[$state] ?? $state).' · '.(ActivityLog::EVENTS[$r->event][0] ?? $r->event)),
                TextColumn::make('label')->label('কোনটা')->wrap()->searchable(),
                TextColumn::make('changes')->label('আগে → পরে')->wrap()->html()
                    ->state(fn (ActivityLog $r) => self::diff($r)),
                TextColumn::make('reason')->label('কারণ')->wrap()->placeholder('—')->searchable(),
            ])
            ->filters([
                SelectFilter::make('subject_type')->label('কী')->options(self::SUBJECTS),
                SelectFilter::make('with_reason')->label('কারণ')->options(['yes' => 'কারণসহ (উল্টানো / এডিট)'])
                    ->query(fn (Builder $query, array $data) => ($data['value'] ?? null) === 'yes' ? $query->whereNotNull('reason') : $query),
            ]);
    }

    public static function diff(ActivityLog $r): string
    {
        $c = (array) ($r->changes ?? []);
        if ($r->event !== 'updated') {
            return e(collect($c)->only(['amount_paisa', 'kind', 'method', 'trx_ref', 'party', 'note', 'total_paisa'])
                ->map(fn ($v, $k) => $k.': '.(is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)))->implode(' · '));
        }

        return collect($c)->map(fn ($v, $k) => '<div><span style="opacity:.7">'.e($k).'</span> '
            .e(self::show($v[0] ?? null)).' → <b>'.e(self::show($v[1] ?? null)).'</b></div>')->implode('');
    }

    private static function show(mixed $v): string
    {
        return $v === null || $v === '' ? '—' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
    }
}
