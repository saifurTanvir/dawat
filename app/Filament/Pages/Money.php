<?php

namespace App\Filament\Pages;

use App\Filament\Support\FeatureGate;
use App\Models\Kitchen;
use App\Models\RoundStop;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Money\CookFees;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\Billing;
use App\Services\Orders\Settlements;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** F28: who holds cash, whom Dawat owes, who still has to pay. */
class Money extends Page
{
    use FeatureGate;

    protected string $view = 'filament.pages.money';

    protected static ?string $slug = 'money';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    // Owner, 8 Dec: up top with customers and cooks
    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $navigationLabel = 'টাকার হিসাব';

    protected static ?string $title = 'টাকার হিসাব';

    protected static ?int $navigationSort = 3;

    protected function getViewData(): array
    {
        $money = app(Settlements::class);

        return [
            'shahidars' => $money->shahidarCash(),
            // Owner, 3 Dec: what each area manager has earned and not been paid yet
            'amPay' => ShahidarPay::owed()->map(fn ($r) => ['shahidar' => User::find($r->shahidar_id), 'owed' => (int) $r->owed, 'boxes' => (int) $r->n])->filter(fn ($r) => $r['shahidar'])->values(),
            'amPayRule' => ShahidarPay::text(),
            'cooks' => $money->cooksDue(),
            'owing' => $money->customersOwing(),
            'dues' => app(Billing::class)->dues()->filter(fn (array $r) => $r['customer']->paysByBill() || $r['billed_due'] > 0)->values(),
            'recent' => Settlement::with(['kitchen', 'shahidar'])->latest('id')->limit(15)->get(),
            // F110: money an area manager gave a cook at her door (outside the return round), not confirmed by her
            'payouts' => Settlement::where('kind', 'cook')->whereNotNull('cash_from_shahidar_id')->whereNull('cook_confirmed_at')
                ->where('created_at', '>', now()->subDays(7))->whereNotIn('id', RoundStop::whereNotNull('settlement_id')->select('settlement_id'))
                ->with(['kitchen.user', 'settler'])->orderByDesc('cook_disputed_at')->latest('id')->limit(50)->get(),
            // F110: boxes and money left at a cook's door that she has not confirmed, or says she did not get
            'returns' => RoundStop::where('kind', 'return')->whereNotNull('picked_at')->whereNull('cook_confirmed_at')
                ->where('picked_at', '>', now()->subDays(7))->with(['kitchen.user', 'shahidar'])
                ->orderByDesc('cook_disputed_at')->orderByDesc('picked_at')->limit(50)->get(),
            // F56
            'feesLine' => collect(app(CookFees::class)->rules(null))->map(fn ($r, $part) => CookFees::PART_LABELS[$part].' '.CookFees::ruleText($r))->implode(', ').' (এলাকা বা গৃহিণীভেদে আলাদা হতে পারে)।',
        ];
    }

    public function receiveCashAction(): Action
    {
        return Action::make('receiveCash')
            ->label('টাকা বুঝে পেয়েছি')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('এই এলাকা ম্যানেজারের কাছে জমা সব নগদ টাকা দাওয়াত বুঝে পেল।')
            ->schema([TextInput::make('note')->label('নোট (ইচ্ছা হলে)')->maxLength(200)])
            ->action(function (array $arguments, array $data) {
                app(Settlements::class)->receiveFromShahidar(User::findOrFail($arguments['shahidar']), auth()->user(), $data['note'] ?? null);
                Notification::make()->title('জমা নেওয়া হয়েছে')->success()->send();
            });
    }

    public function payShahidarAction(): Action
    {
        return Action::make('payShahidar')
            ->label('আয় দিয়েছি')
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription('এই এলাকা ম্যানেজারের এখন পর্যন্ত সব আয় দেওয়া হিসেবে লেখা হবে। উনি অ্যাপে "আমার আয়"-এ দেখবেন।')
            ->schema([TextInput::make('note')->label('কীভাবে দিলেন (নগদ/বিকাশ, নোট)')->maxLength(200)])
            ->action(function (array $arguments, array $data) {
                app(ShahidarPay::class)->pay(User::findOrFail($arguments['shahidar']), auth()->user(), $data['note'] ?? null);
                Notification::make()->title('আয় দেওয়া লেখা হয়েছে')->success()->send();
            });
    }

    public function payCookAction(): Action
    {
        return Action::make('payCook')
            ->label('পরিশোধ করেছি')
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription('এই গৃহিণীর এখন পর্যন্ত সব পাওনা পরিশোধ হিসেবে লেখা হবে।')
            ->schema([TextInput::make('note')->label('কীভাবে দিলেন (নগদ/বিকাশ, নোট)')->maxLength(200)])
            ->action(function (array $arguments, array $data) {
                app(Settlements::class)->payCook(Kitchen::findOrFail($arguments['kitchen']), auth()->user(), $data['note'] ?? null);
                Notification::make()->title('পরিশোধ লেখা হয়েছে')->success()->send();
            });
    }
}
