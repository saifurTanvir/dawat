<?php

namespace App\Filament\Pages;

use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\Kitchen;
use App\Models\RoundStop;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\DoorPayouts;
use App\Services\Money\ShahidarPay;
use App\Services\Orders\Billing;
use App\Services\Orders\Settlements;
use App\Services\Push\Push;
use App\Support\BnDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
            'feesLine' => collect(app(CookFees::class)->rules(null))->map(fn ($r, $part) => CookFees::PART_LABELS[$part].' '.CookFees::ruleText($r))->implode(', ')
                .(BoxCost::cookPerPlate() ? ', খাবারের বক্সের ভাগ '.BnDate::taka(BoxCost::cookPerPlate()).' প্রতি প্লেট' : '').' (এলাকা বা গৃহিণীভেদে আলাদা হতে পারে)।', // F215
        ];
    }

    public function receiveCashAction(): Action
    {
        return Action::make('receiveCash')
            ->label('টাকা বুঝে পেয়েছি')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('এনার কাছে জমা সব নগদ টাকা দাওয়াত বুঝে পেল (অপারেশন হেডের হলে রাইডারদের কাছ থেকে উনি যা বুঝে নিয়েছেন)।')
            // F220: cash or bKash — it goes into Dawat's cash box
            ->schema([
                Select::make('method')->label('কীভাবে পেলেন')->options(['cash' => 'নগদ', 'bkash' => 'বিকাশ'])->default('cash')->required()->native(false),
                TextInput::make('note')->label('নোট (ইচ্ছা হলে)')->maxLength(200),
            ])
            ->action(function (array $arguments, array $data) {
                $s = app(Settlements::class)->receiveFromShahidar(User::findOrFail($arguments['shahidar']), auth()->user(), $data['note'] ?? null);
                $s->forceFill(['method' => $data['method'] ?? 'cash'])->save();
                Notification::make()->title('জমা নেওয়া হয়েছে')->success()->send();
            });
    }

    /** F186 (owner, 11 Dec): riders paying cooks at their door is off; Dawat pays them. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('doorPayouts')
                ->label(fn () => DoorPayouts::enabled() ? 'রাইডার দরজায় গৃহিণীকে টাকা দেন: চালু' : 'রাইডার দরজায় গৃহিণীকে টাকা দেন: বন্ধ')
                ->color('gray')->visible(fn () => auth()->user()?->isAdmin())
                ->requiresConfirmation()
                ->modalDescription(fn () => DoorPayouts::enabled()
                    ? 'বন্ধ করলে রাইডার আর গৃহিণীকে টাকা দিতে পারবেন না — দাওয়াত নিজে বিকাশে বা হাতে দেবে ("পরিশোধ করেছি")।'
                    : 'চালু করলে রাইডার গৃহিণীর টাকার দিনে নিজের হাতের নগদ থেকে দরজায় দিতে পারবেন।')
                ->action(fn () => AppSetting::put('door_payouts', ['on' => ! DoorPayouts::enabled()], auth()->user())),
        ];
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
            // F219: cash or bKash — cash comes out of Dawat's cash box
            ->schema(function (array $arguments) {
                $early = Kitchen::find($arguments['kitchen'] ?? 0)?->paidOn(now('Asia/Dhaka')) === false;

                return [
                    Select::make('method')->label('কীভাবে দিলেন')->options(['cash' => 'নগদ', 'bkash' => 'বিকাশ'])->default('cash')->required()->native(false),
                    TextInput::make('note')->label($early ? 'আজ ওঁর টাকার দিন নয় — কেন আগে দিচ্ছেন?' : 'নোট (ইচ্ছা হলে)')->required($early)->maxLength(200),
                ];
            })
            ->action(function (array $arguments, array $data) {
                $kitchen = Kitchen::findOrFail($arguments['kitchen']);
                $s = app(Settlements::class)->payCook($kitchen, auth()->user(), $data['note'] ?? null);
                $s->forceFill(['method' => $data['method'] ?? 'cash'])->save();
                // F186: she hears it at once, and sees it under "পাওয়া টাকা".
                Push::toUser($kitchen->user_id, 'দাওয়াত আপনাকে '.BnDate::taka((int) $s->amount_paisa).' দিয়েছে 💰',
                    (($data['method'] ?? 'cash') === 'bkash' ? 'বিকাশে' : 'নগদে').(filled($data['note'] ?? null) ? ' · '.$data['note'] : '').' — আপনার এখন পর্যন্ত পাওনা পরিশোধ হলো।', '/cook/paid', 'cook-paid-'.$s->id);
                Notification::make()->title('পরিশোধ লেখা হয়েছে — গৃহিণী খবর পেয়েছেন')->success()->send();
            });
    }
}
