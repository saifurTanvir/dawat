<?php

namespace App\Filament\Pages;

use App\Enums\StaffTaskStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Concerns\StaffTaskTabs;
use App\Filament\Support\StaffTaskColumns;
use App\Models\Order;
use App\Models\StaffTask;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Owner (24 Dec): a team member's own list. "অনলাইন" when sitting down to work, "অফলাইন" on a break;
 * each task moves along (শুরু করলাম, কতটা হলো, শেষ) and the admins hear of it. Every staff member has it.
 */
class MyTasksPage extends Page implements HasTable
{
    use InAdminMenu;
    use InteractsWithTable;
    use StaffTaskTabs;

    protected string $view = 'filament.pages.my-tasks';

    protected static ?string $slug = 'my-tasks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckCircle;

    protected static string|UnitEnum|null $navigationGroup = 'আজকের কাজ';

    protected static ?string $navigationLabel = 'আমার কাজ';

    protected static ?string $title = 'আমার কাজ';

    #[Url]
    public ?string $day = null;

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public static function getNavigationBadge(): ?string
    {
        $n = StaffTask::where('user_id', auth()->id())->whereDate('day', StaffTasks::today())
            ->whereIn('status', [StaffTaskStatus::Todo->value, StaffTaskStatus::Doing->value])->count();

        return $n ? Order::banglaDigits($n) : null;
    }

    public function mount(): void
    {
        StaffTasks::carryForward();
    }

    public function theDay(): string
    {
        try {
            return $this->day ? Carbon::parse($this->day)->toDateString() : StaffTasks::today();
        } catch (\Throwable) {
            return StaffTasks::today();
        }
    }

    public function isToday(): bool
    {
        return $this->theDay() === StaffTasks::today();
    }

    public function online(): bool
    {
        return (bool) StaffTasks::openSession(auth()->user());
    }

    public function getSubheading(): ?string
    {
        $u = auth()->user();
        $time = 'কাজের সময়: '.StaffTasks::duration(StaffTasks::minutesOn($u->id, $this->theDay()));
        if (! $this->isToday()) {
            return BnDate::day($this->theDay()).' · '.$time;
        }
        $open = StaffTasks::openSession($u);

        return ($open ? '🟢 অনলাইন, '.StaffTasks::clock($open->started_at).' থেকে' : '⚪ অফলাইন — কাজে বসলে "অনলাইন" চাপুন').' · আজ '.$time;
    }

    protected function getHeaderActions(): array
    {
        $d = Carbon::parse($this->theDay());

        return [
            Action::make('online')->label('অনলাইন — কাজ শুরু')->icon(Heroicon::OutlinedPlay)->color('success')
                ->visible(fn () => $this->isToday() && ! $this->online())
                ->action(function () {
                    StaffTasks::goOnline(auth()->user());
                    Notification::make()->title('আপনি এখন অনলাইন')->success()->send();
                }),
            Action::make('offline')->label('অফলাইন — বিরতি / শেষ')->icon(Heroicon::OutlinedPause)->color('gray')
                ->visible(fn () => $this->isToday() && $this->online())
                ->action(function () {
                    StaffTasks::goOffline(auth()->user());
                    Notification::make()->title('আপনি এখন অফলাইন')->body('ফিরে এসে আবার "অনলাইন" চাপুন।')->send();
                }),
            Action::make('prev')->label('আগের দিন')->icon(Heroicon::OutlinedChevronLeft)->color('gray')->url(static::getUrl(['day' => $d->copy()->subDay()->toDateString()])),
            Action::make('today')->label('আজ')->color('gray')->url(static::getUrl())->visible(! $this->isToday()),
        ];
    }

    protected function dayTasks(): Builder
    {
        return StaffTask::query()->where('user_id', auth()->id())->whereDate('day', $this->theDay())
            ->where('status', '!=', StaffTaskStatus::Dropped->value);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->showTasks($this->dayTasks()))
            ->defaultSort('position')
            ->paginated(false)
            ->emptyStateHeading(fn () => match ($this->show) {
                'done' => 'এখনো কোনো কাজ শেষ হয়নি',
                'open' => $this->tabCounts()['all'] ? 'সব কাজ শেষ 🎉' : ($this->isToday() ? 'আজ এখনো কাজ দেওয়া হয়নি' : 'এই দিনে কোনো কাজ ছিল না'),
                default => $this->isToday() ? 'আজ এখনো কাজ দেওয়া হয়নি' : 'এই দিনে কোনো কাজ ছিল না',
            })
            ->columns(StaffTaskColumns::columns())
            ->recordActions([
                Action::make('start')->label('শুরু করলাম')->icon(Heroicon::OutlinedPlay)->color('warning')->button()
                    ->visible(fn (StaffTask $t) => $this->isToday() && $t->status === StaffTaskStatus::Todo)
                    ->action(fn (StaffTask $t) => StaffTasks::update($t, auth()->user(), StaffTaskStatus::Doing, max(10, $t->progress))),
                Action::make('done')->label('শেষ')->icon(Heroicon::OutlinedCheck)->color('success')->button()
                    ->visible(fn (StaffTask $t) => $this->isToday() && $t->status !== StaffTaskStatus::Done)
                    ->action(fn (StaffTask $t) => StaffTasks::update($t, auth()->user(), StaffTaskStatus::Done)),
                StaffTaskColumns::updateAction()->visible(fn () => $this->isToday()),
                StaffTaskColumns::timeAction()->iconButton()->tooltip('সময় লিখুন'),
                StaffTaskColumns::historyAction()->iconButton(),
            ]);
    }
}
