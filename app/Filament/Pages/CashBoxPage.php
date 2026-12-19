<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\CashEntry;
use App\Services\Money\DawatCash;
use App\Support\MoneyProof;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * F220 (owner, 18 Dec): "দাওয়াতের ক্যাশবাক্স" — Dawat's own cash and bKash: what came in, what went
 * out, the balance, and a count of the cash in hand against the book.
 */
class CashBoxPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.cash-box';

    protected static ?string $slug = 'taka/cash-box';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?string $navigationLabel = 'দাওয়াতের ক্যাশবাক্স';

    protected static ?string $title = 'দাওয়াতের ক্যাশবাক্স';

    protected static ?int $navigationSort = 3;

    public string $period = 'today';

    protected function range(): array
    {
        $today = now('Asia/Dhaka');

        return match ($this->period) {
            'week' => [$today->copy()->startOfWeek(Carbon::SUNDAY)->toDateString(), $today->toDateString()],
            'month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            default => [$today->toDateString(), $today->toDateString()],
        };
    }

    protected function getViewData(): array
    {
        [$from, $to] = $this->range();

        return ['s' => app(DawatCash::class)->summary($from, $to)];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->entryAction('expense', 'খরচ লিখুন', 'danger'),
            $this->entryAction('income', 'অন্য আয় লিখুন', 'success'),
            $this->entryAction('count', 'গুনে দেখলাম', 'gray'),
            $this->entryAction('opening', 'শুরুর টাকা', 'gray'),
        ];
    }

    private function entryAction(string $kind, string $label, string $color): Action
    {
        return Action::make($kind)->label($label)->color($color)
            ->schema(array_values(array_filter([
                DatePicker::make('on')->label('তারিখ')->default(now('Asia/Dhaka')->toDateString())->required()->native(false),
                $kind === 'expense' ? Select::make('category')->label('কিসের খরচ')->options(CashEntry::EXPENSES)->required()->native(false) : null,
                ...($kind === 'count' ? [Select::make('method')->label('কোন চ্যানেল')->options(MoneyProof::CHANNELS)->default('cash')->required()->native(false)] : MoneyProof::fields()), // F222
                TextInput::make('taka')->label($kind === 'count' ? 'গুনে কত পেলেন (৳)' : 'টাকা (৳)')->numeric()->minValue(0)->maxValue(10000000)->required(),
                TextInput::make('note')->label('নোট')->maxLength(200),
            ])))
            ->action(function (array $data) use ($kind) {
                $e = CashEntry::create([
                    'on' => $data['on'], 'kind' => $kind, 'category' => $data['category'] ?? null, 'method' => $data['method'],
                    'amount_paisa' => (int) round(((float) $data['taka']) * 100), 'note' => $data['note'] ?? null, 'created_by' => auth()->id(),
                ]);
                if ($kind !== 'count') {
                    MoneyProof::save($e, $data);
                }
                Notification::make()->title('লেখা হয়েছে')->success()->send();
            });
    }
}
