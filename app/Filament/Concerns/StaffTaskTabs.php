<?php

namespace App\Filament\Concerns;

use App\Enums\StaffTaskStatus;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * F245 (owner, 27 Dec): a task list opens on the open tasks (শুরু হয়নি + চলছে);
 * "শেষ" and "সব" are a tap away.
 */
trait StaffTaskTabs
{
    #[Url]
    public string $show = 'open';

    public const TABS = ['open' => 'খোলা', 'done' => 'শেষ', 'all' => 'সব'];

    /** The page's tasks for the day, before the tab is applied. */
    abstract protected function dayTasks(): Builder;

    public function showTasks(Builder $query): Builder
    {
        return match ($this->show) {
            'done' => $query->where('status', StaffTaskStatus::Done->value),
            'all' => $query,
            default => $query->whereIn('status', [StaffTaskStatus::Todo->value, StaffTaskStatus::Doing->value]),
        };
    }

    /** @return array<string, int> */
    public function tabCounts(): array
    {
        $all = $this->dayTasks()->pluck('status');

        return [
            'open' => $all->filter(fn ($s) => $s->isOpen())->count(),
            'done' => $all->filter(fn ($s) => $s === StaffTaskStatus::Done)->count(),
            'all' => $all->count(),
        ];
    }

    public function pickTab(string $tab): void
    {
        $this->show = array_key_exists($tab, self::TABS) ? $tab : 'open';
        $this->resetTable();
    }
}
