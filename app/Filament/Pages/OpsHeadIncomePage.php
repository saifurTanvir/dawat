<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Money\OpsHeadPay;
use App\Support\MoneyProof;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F184: the Operation Head's earnings — her own on her account; every Operation Head's
 * with "দিয়েছি" and the rule (how much, from where) for admins.
 */
class OpsHeadIncomePage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.ops-head-income';

    protected static ?string $slug = 'ops-head-income';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'অপারেশন হেডের আয়';

    protected static ?string $title = 'অপারেশন হেডের আয়';

    protected static ?int $navigationSort = 19;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rule')->label('হিসাবের নিয়ম')->icon(Heroicon::OutlinedCog6Tooth)->color('gray')
                ->visible(fn () => (bool) auth()->user()?->isAdmin())
                ->modalDescription('বদলালে শুধু এর পরে ডেলিভারি হওয়া বক্সে খাটবে।')
                ->fillForm(fn () => ['pct' => OpsHeadPay::rule()['pct_bp'] / 100, 'source' => OpsHeadPay::rule()['source']])
                ->schema([
                    TextInput::make('pct')->label('ডেলিভারি চার্জের কত %')->numeric()->required()->minValue(0)->maxValue(100)->step(0.5),
                    Select::make('source')->label('টাকাটা কোথা থেকে যাবে')->options(OpsHeadPay::SOURCES)->required(),
                ])
                ->action(function (array $data) {
                    AppSetting::put(OpsHeadPay::KEY, ['pct_bp' => (int) round((float) $data['pct'] * 100), 'source' => $data['source']], auth()->user());
                    Notification::make()->title('নিয়ম সেভ হয়েছে')->success()->send();
                }),
        ];
    }

    public function payAction(): Action
    {
        return Action::make('pay')->label('দিয়েছি')->color('primary')->requiresConfirmation()
            ->visible(fn () => (bool) auth()->user()?->isAdmin())
            ->modalDescription('ওনার সব পাওনা দেওয়া হলো বলে লেখা হবে।')
            ->schema([...MoneyProof::fields(), TextInput::make('note')->label('নোট (ইচ্ছা হলে)')->maxLength(200)]) // F222
            ->action(function (array $arguments, array $data) {
                try {
                    MoneyProof::save(app(OpsHeadPay::class)->pay(User::findOrFail($arguments['head']), auth()->user(), $data['note'] ?? null), $data);
                    Notification::make()->title('দেওয়া লেখা হয়েছে')->success()->send();
                } catch (ValidationException $e) {
                    Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
                }
            });
    }

    protected function getViewData(): array
    {
        $me = auth()->user();
        $heads = $me->isAdmin()
            ? User::whereIn('id', OpsHeadPay::owed()->keys())->orWhereHas('roles.permissions', fn ($q) => $q->where('name', 'feature:dispatch'))->orderBy('name')->get()
            : collect([$me]);

        return [
            'rule' => OpsHeadPay::text(),
            'rows' => $heads->map(fn (User $u) => ['user' => $u] + app(OpsHeadPay::class)->income($u))->all(),
            'admin' => $me->isAdmin(),
        ];
    }
}
