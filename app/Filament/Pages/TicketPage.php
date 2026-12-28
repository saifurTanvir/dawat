<?php

namespace App\Filament\Pages;

use App\Filament\Support\StaffTaskColumns;
use App\Models\Order;
use App\Models\StaffTask;
use App\Services\Staff\StaffTasks;
use App\Support\BnDate;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;

/**
 * F251 (owner, 29 Dec): one team task as a ticket — its number (T-123), everything about it across
 * the days it was carried, and its comments. Open to the person, whoever gave it and admins;
 * comments also after it is closed.
 */
class TicketPage extends Page
{
    protected string $view = 'filament.pages.ticket';

    protected static ?string $slug = 'ticket';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public ?string $id = null;

    public string $body = '';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isTeam(); // admins and staff
    }

    /** "123", "T-123" or "t123" all open T-123. */
    public function ticket(): ?StaffTask
    {
        $n = (int) preg_replace('/\D/', '', (string) $this->id);
        $t = $n ? StaffTask::find($n) : null;
        $t = $t?->root();

        return $t && $t->canSeeTicket(auth()->user()) ? $t : null;
    }

    /** Where the ticket stands now — the last day it was carried to. */
    public function now(): ?StaffTask
    {
        $t = $this->ticket();

        return $t ? (StaffTasks::latest($t->id) ?? $t) : null;
    }

    public function getTitle(): string
    {
        $t = $this->ticket();

        return $t ? $t->key().' · '.$t->title : 'টিকিট';
    }

    protected function getHeaderActions(): array
    {
        $t = $this->ticket();
        if (! $t) {
            return [];
        }

        return [
            Action::make('copyTicket')->label('টিকিট কপি করুন')->icon(Heroicon::OutlinedLink)->color('gray')
                ->modalHeading($t->key())
                ->modalDescription('কপি করে যাঁকে জিজ্ঞেস করবেন তাঁকে পাঠান — লিংকে চাপলে এই টিকিটটাই খুলবে।')
                ->modalContent(fn () => view('filament.share-text', ['text' => $this->copyText()]))
                ->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ'),
            StaffTaskColumns::timeAction()->record($this->now())
                ->visible(fn () => $this->now()?->user_id === auth()->id() || auth()->user()?->isAdmin()),
        ];
    }

    public function copyText(): string
    {
        $t = $this->ticket();
        $now = $this->now();

        return $t->key().' · '.$t->title."\n".'অবস্থা: '.$now->status->label().($now->user ? ' · '.($now->user->name ?: $now->user->phone) : '')
            ."\n".url(StaffTasks::ticketUrl($t));
    }

    public function addComment(): void
    {
        $t = $this->ticket();
        $this->validate(['body' => 'required|string|max:4000'], ['body.required' => 'কিছু লিখুন']);
        abort_unless($t, 404);
        StaffTasks::comment($t, auth()->user(), $this->body);
        $this->body = '';
        Notification::make()->title('কমেন্ট দেওয়া হয়েছে')->success()->send();
    }

    /** @return list<array{when: string, text: string}> the ticket's days */
    public function days(): array
    {
        $t = $this->ticket();
        $out = [];
        for ($d = $t, $i = 0; $d && $i < 400; $i++, $d = StaffTask::where('carried_from_id', $d->id)->first()) {
            $out[] = ['when' => BnDate::day($d->day), 'text' => $d->status->label().($d->note ? ' · 💬 '.$d->note : '')];
        }

        return $out;
    }

    public function daysCount(): string
    {
        return Order::banglaDigits(count($this->days()));
    }
}
