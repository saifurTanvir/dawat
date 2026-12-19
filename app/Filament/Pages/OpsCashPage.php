<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\CashHandover;
use App\Models\User;
use App\Services\Money\CashHandovers;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F186 (owner, 11 Dec): "হাতের টাকা" for the Operation Head — riders' cash she has to take
 * ("বুঝে পেয়েছি" / "পাইনি"), what she holds, and "দাওয়াতকে দিলাম". Admins see every head's.
 */
class OpsCashPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.ops-cash';

    protected static ?string $slug = 'ops-cash';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'হাতের টাকা (রাইডার থেকে)';

    protected static ?string $title = 'হাতের টাকা — রাইডার থেকে দাওয়াতে';

    protected static ?int $navigationSort = 19;

    protected function getViewData(): array
    {
        $me = auth()->user();
        $all = $me->isAdmin();
        $heads = $all ? CashHandovers::heads() : collect([$me]);
        $riders = User::role(Roles::SHAHIDAR)->orderBy('name')->get();

        return [
            'waiting' => CashHandover::whereNotNull('to_user_id')->whereNull('confirmed_at')->whereNull('rejected_at')
                ->when(! $all, fn ($q) => $q->where('to_user_id', $me->id))->with(['from', 'to'])->oldest('id')->get(),
            'heads' => $heads->map(fn (User $h) => [
                'user' => $h,
                'held' => CashHandovers::held($h),
                'said' => (int) CashHandover::where('from_user_id', $h->id)->whereNull('to_user_id')->whereNull('confirmed_at')->whereNull('rejected_at')->sum('amount_paisa'),
            ]),
            'riders' => $riders->map(fn (User $r) => ['user' => $r, 'held' => CashHandovers::held($r)])->filter(fn ($r) => $r['held'] > 0)->values(),
            'recent' => CashHandover::with(['from', 'to', 'confirmer'])->when(! $all, fn ($q) => $q->where(fn ($q) => $q->where('to_user_id', $me->id)->orWhere('from_user_id', $me->id)))
                ->latest('id')->limit(20)->get(),
            'isHead' => $me->hasRole(CashHandovers::HEAD_ROLE),
        ];
    }

    public function gotAction(): Action
    {
        return Action::make('got')->label('বুঝে পেয়েছি')->color('success')->requiresConfirmation()
            ->modalDescription('টাকা গুনে নিয়েছেন? এখন থেকে এই টাকা আপনার হাতে ধরা হবে।')
            ->action(fn (array $arguments) => $this->answer((int) $arguments['id'], true, null));
    }

    public function notGotAction(): Action
    {
        return Action::make('notGot')->label('পাইনি')->color('danger')->requiresConfirmation()
            ->schema([TextInput::make('note')->label('কী হয়েছে (ইচ্ছা হলে)')->maxLength(200)])
            ->action(fn (array $arguments, array $data) => $this->answer((int) $arguments['id'], false, $data['note'] ?? null));
    }

    public function giveDawatAction(): Action
    {
        return Action::make('giveDawat')->label('দাওয়াতকে দিলাম')->color('primary')->requiresConfirmation()
            ->modalDescription('আপনার হাতের সব টাকা দাওয়াতকে (অ্যাডমিনকে) দিয়েছেন? অ্যাডমিন গুনে "টাকা বুঝে পেয়েছি" চাপবেন।')
            ->schema([TextInput::make('note')->label('কীভাবে দিলেন (হাতে / বিকাশ, নোট)')->maxLength(200)])
            ->action(function (array $data) {
                try {
                    app(CashHandovers::class)->giveToDawat(auth()->user(), $data['note'] ?? null);
                    Notification::make()->title('অ্যাডমিনকে জানানো হলো — উনি বুঝে নিলে আপনার হাত থেকে কমবে')->success()->send();
                } catch (ValidationException $e) {
                    Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
                }
            });
    }

    private function answer(int $id, bool $got, ?string $note): void
    {
        try {
            app(CashHandovers::class)->answer(CashHandover::findOrFail($id), auth()->user(), $got, $note);
            Notification::make()->title($got ? 'বুঝে নেওয়া হলো' : 'রাইডারকে জানানো হলো')->success()->send();
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
        }
    }
}
