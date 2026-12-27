<?php

namespace App\Filament\Pages;

use App\Enums\MeetingStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Meetings\MeetingResource;
use App\Models\Meeting;
use App\Support\AdminFeatures;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use UnitEnum;

/** F247 (owner, 28 Dec): every decision from the meetings one was in, newest first, searchable. */
class DecisionsPage extends Page
{
    use InAdminMenu;

    protected string $view = 'filament.pages.decisions';

    protected static ?string $slug = 'decisions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'মিটিং ও পরিকল্পনা';

    protected static ?string $navigationLabel = 'সিদ্ধান্তের খাতা';

    protected static ?string $title = 'সিদ্ধান্তের খাতা';

    #[Url]
    public string $q = '';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    /** @return Collection<int, array{text: string, meeting: Meeting, url: string}> */
    public function decisions(): Collection
    {
        $q = mb_strtolower(trim($this->q));

        return Meeting::query()->visibleTo(auth()->user())->where('status', '!=', MeetingStatus::Cancelled->value)
            ->whereNotNull('decisions')->orderByDesc('starts_at')->limit(500)->get()
            ->flatMap(fn (Meeting $m) => collect($m->decisions ?? [])->filter(fn ($d) => is_string($d) && trim($d) !== '')
                ->map(fn (string $d) => ['text' => $d, 'meeting' => $m, 'url' => MeetingResource::getUrl('view', ['record' => $m])]))
            ->filter(fn (array $r) => $q === '' || str_contains(mb_strtolower($r['text'].' '.$r['meeting']->title), $q))
            ->values();
    }
}
