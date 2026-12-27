<?php

namespace App\Filament\Pages;

use App\Enums\MeetingStatus;
use App\Enums\PlanStatus;
use App\Enums\StaffTaskStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Meetings\MeetingResource;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Meeting;
use App\Models\Plan;
use App\Models\PlanStep;
use App\Models\StaffTask;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use App\Support\DhakaTime;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * F247 (owner, 28 Dec): the week, day by day — meetings, plan steps and plan ends, and team tasks'
 * due dates. Each person sees what they may see (admins everything).
 */
class SchedulePage extends Page
{
    use InAdminMenu;

    protected string $view = 'filament.pages.schedule';

    protected static ?string $slug = 'schedule';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'মিটিং ও পরিকল্পনা';

    protected static ?string $navigationLabel = 'সময়সূচি';

    protected static ?string $title = 'সময়সূচি';

    #[Url]
    public ?string $week = null;

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    /** The Saturday that starts the shown week (Dhaka). */
    public function start(): Carbon
    {
        try {
            $d = $this->week ? Carbon::parse($this->week, DhakaTime::TZ) : Carbon::parse(StaffTasks::today(), DhakaTime::TZ);
        } catch (\Throwable) {
            $d = Carbon::parse(StaffTasks::today(), DhakaTime::TZ);
        }

        return $d->startOfDay()->subDays(($d->dayOfWeek + 1) % 7); // Saturday
    }

    public function getSubheading(): ?string
    {
        $s = $this->start();

        return BnDate::day($s).' – '.BnDate::day($s->copy()->addDays(6));
    }

    protected function getHeaderActions(): array
    {
        $s = $this->start();

        return [
            Action::make('prev')->label('আগের সপ্তাহ')->icon(Heroicon::OutlinedChevronLeft)->color('gray')->url(static::getUrl(['week' => $s->copy()->subWeek()->toDateString()])),
            Action::make('now')->label('এই সপ্তাহ')->color('gray')->url(static::getUrl()),
            Action::make('next')->label('পরের সপ্তাহ')->icon(Heroicon::OutlinedChevronRight)->color('gray')->url(static::getUrl(['week' => $s->copy()->addWeek()->toDateString()])),
            Action::make('meeting')->label('নতুন মিটিং')->icon(Heroicon::OutlinedPlus)->url(MeetingResource::getUrl('create')),
        ];
    }

    /**
     * @return Collection<string, array{date: Carbon, today: bool, items: list<array{time: ?string, kind: string, text: string, url: ?string, red: bool, done: bool}>}>
     */
    public function days(): Collection
    {
        $user = auth()->user();
        $from = $this->start();
        $to = $from->copy()->addDays(6)->endOfDay();
        $today = StaffTasks::today();
        $items = collect();

        // meetings
        Meeting::query()->visibleTo($user)->whereBetween('starts_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->where('status', '!=', MeetingStatus::Cancelled->value)->orderBy('starts_at')->get()
            ->each(function (Meeting $m) use ($items) {
                $at = $m->starts_at->copy()->timezone(DhakaTime::TZ);
                $items->push(['day' => $at->toDateString(), 'sort' => $at->format('H:i'), 'time' => StaffTasks::clock($m->starts_at), 'kind' => '👥 মিটিং',
                    'text' => $m->title.($m->place ? ' · '.$m->place : ''), 'url' => MeetingResource::getUrl('view', ['record' => $m]), 'red' => false, 'done' => $m->status === MeetingStatus::Done]);
            });

        // plan steps and plan ends
        $plans = Plan::query()->visibleTo($user)->whereIn('status', [PlanStatus::Draft->value, PlanStatus::Active->value])->pluck('id');
        PlanStep::with(['plan', 'user'])->whereIn('plan_id', $plans)->whereBetween('due_on', [$from->toDateString(), $to->toDateString()])->get()
            ->each(function (PlanStep $s) use ($items) {
                $items->push(['day' => $s->due_on->toDateString(), 'sort' => '99', 'time' => null, 'kind' => '🚩 ধাপ',
                    'text' => $s->title.' — '.$s->plan->title.($s->user ? ' · '.($s->user->name ?: $s->user->phone) : ''),
                    'url' => PlanResource::getUrl('view', ['record' => $s->plan_id]), 'red' => $s->isLate(), 'done' => $s->isDone()]);
            });
        Plan::whereIn('id', $plans)->whereBetween('ends_on', [$from->toDateString(), $to->toDateString()])->get()
            ->each(function (Plan $p) use ($items) {
                $items->push(['day' => $p->ends_on->toDateString(), 'sort' => '98', 'time' => null, 'kind' => '🏁 শেষ দিন',
                    'text' => $p->title, 'url' => PlanResource::getUrl('view', ['record' => $p]), 'red' => false, 'done' => false]);
            });

        // team tasks due (one's own; admins everyone's) — only where the task is now, not the days it passed through
        StaffTask::with('user')->whereBetween('due_on', [$from->toDateString(), $to->toDateString()])
            ->whereNotIn('status', [StaffTaskStatus::Dropped->value])->whereNull('carried_at')
            ->when(! $user?->isAdmin(), fn ($q) => $q->where('user_id', $user?->id ?? 0))->get()
            ->each(function (StaffTask $t) use ($items, $user) {
                $items->push(['day' => $t->due_on->toDateString(), 'sort' => '99', 'time' => null, 'kind' => '✅ কাজের শেষ তারিখ',
                    'text' => $t->title.($user?->isAdmin() && $t->user ? ' · '.($t->user->name ?: $t->user->phone) : ''),
                    'url' => $user?->isAdmin() ? StaffTasksPage::getUrl(['day' => $t->day->toDateString()]) : MyTasksPage::getUrl(['day' => $t->day->toDateString()]),
                    'red' => $t->isOverdue(), 'done' => $t->status === StaffTaskStatus::Done]);
            });

        return collect(range(0, 6))->mapWithKeys(function (int $i) use ($from, $items, $today) {
            $d = $from->copy()->addDays($i);

            return [$d->toDateString() => ['date' => $d, 'today' => $d->toDateString() === $today,
                'items' => $items->where('day', $d->toDateString())->sortBy('sort')->values()->all()]];
        });
    }
}
