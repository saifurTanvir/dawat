<?php

namespace App\Filament\Support;

use App\Enums\StaffTaskStatus;
use App\Models\Order;
use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Services\Staff\StaffTasks;
use App\Support\BnDate;
use App\Support\DhakaTime;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/** Owner (24 Dec): the task columns and the "আপডেট দিন" form, the same for the person and the admin. */
final class StaffTaskColumns
{
    /** One card per task (fits a phone): "১. কাজ", details, then the badges, then the last update. */
    public static function columns(): array
    {
        return [
            Stack::make([
                TextColumn::make('title')->wrap()->weight('medium')
                    ->formatStateUsing(fn (StaffTask $t, $state) => Order::banglaDigits($t->position).'. '.$state)
                    ->color(fn (StaffTask $t) => $t->isCarried() && $t->status->isOpen() ? 'danger' : null),
                TextColumn::make('details')->wrap()->color('gray')->size('sm'),
                // F251: the ticket's number, its comments, a tap to open it
                TextColumn::make('ticket')->size('sm')->color('primary')
                    ->state(function (StaffTask $t) {
                        $root = $t->root();
                        $n = $root->comments()->count();

                        return $root->key().($n ? ' · 💬 '.Order::banglaDigits($n).'টা কমেন্ট' : '');
                    })
                    ->url(fn (StaffTask $t) => StaffTasks::ticketUrl($t)),
                Split::make([
                    TextColumn::make('status')->badge()->grow(false)
                        ->formatStateUsing(fn (StaffTask $t) => $t->status->label().($t->status === StaffTaskStatus::Doing ? ' · '.Order::banglaDigits($t->progress).'%' : '')),
                    TextColumn::make('carried')->badge()->color('danger')->grow(false)
                        ->state(fn (StaffTask $t) => $t->isCarried() ? 'আগের দিনের · '.Order::banglaDigits($t->daysLate()).' দিন ধরে' : null)
                        ->tooltip(fn (StaffTask $t) => $t->isCarried() ? 'প্রথম দেওয়া হয়েছিল '.BnDate::day($t->first_day) : null),
                ])->extraAttributes(['style' => 'margin-top:.35rem']),
                // F245: estimate · real · start · end · due — red when late or over the estimate
                TextColumn::make('times')->html()->wrap()->size('sm')->state(fn (StaffTask $t) => self::timesLine($t)),
                TextColumn::make('note')->wrap()->size('sm')->color('gray')
                    ->formatStateUsing(fn (StaffTask $t, $state) => '💬 '.$state.($t->status_at ? ' · '.StaffTasks::clock($t->status_at) : '')),
            ])->space(1),
        ];
    }

    /** F245: one short line of the ticket's times; null when none was written yet. */
    public static function timesLine(StaffTask $t): ?string
    {
        $red = fn (string $x) => '<span style="color:rgb(220 38 38);font-weight:600">'.$x.'</span>';
        $parts = [];
        if ($t->estimate_minutes) {
            $parts[] = 'আনুমানিক '.e(StaffTasks::short($t->estimate_minutes));
        }
        if ($t->spent_minutes) {
            $x = 'আসল '.e(StaffTasks::short($t->spent_minutes));
            $parts[] = $t->isOverEstimate() ? $red($x) : $x;
        }
        if ($t->started_at) {
            $parts[] = 'শুরু '.e(BnDate::dayTime($t->started_at));
        }
        if ($t->ended_at) {
            $parts[] = 'শেষ '.e(BnDate::dayTime($t->ended_at));
        }
        if ($t->ongoing) {
            $parts[] = 'চলমান কাজ'; // F248: no deadline
        }
        if ($t->repeat_id) {
            $parts[] = '🔁 নিয়মিত';
        }
        if ($t->due_on) {
            $x = 'শেষ করতে হবে '.e(BnDate::day($t->due_on)).'-এর মধ্যে';
            $parts[] = $t->isOverdue() ? $red($x.' — দেরি হয়েছে') : $x;
        }

        return $parts ? '⏱ '.implode(' · ', $parts) : null;
    }

    /**
     * F245: the person writes when the task started and ended and how long it really took —
     * before or after it is closed. Empty times open filled with "now", to change if needed.
     */
    public static function timeAction(): Action
    {
        return Action::make('times')->label('সময় লিখুন')->icon(Heroicon::OutlinedClock)->color('gray')
            ->modalHeading(fn (StaffTask $t) => Order::banglaDigits($t->position).'. '.$t->title)
            ->modalDescription(fn (StaffTask $t) => trim(($t->estimate_minutes ? 'আনুমানিক সময় '.StaffTasks::short($t->estimate_minutes).'। ' : '').($t->due_on ? 'শেষ করতে হবে '.BnDate::day($t->due_on).'-এর মধ্যে।' : '')) ?: null)
            ->fillForm(fn (StaffTask $t) => [
                // stored in UTC; the pickers show and take Dhaka time
                'started_at' => ($t->started_at ?? now())->utc()->format('Y-m-d H:i:s'),
                'ended_at' => ($t->ended_at ?? now())->utc()->format('Y-m-d H:i:s'),
                'spent' => $t->spent_minutes ? StaffTasks::short($t->spent_minutes) : null,
            ])
            ->schema([
                DateTimePicker::make('started_at')->label('কখন শুরু করলেন')->native(false)->seconds(false)->timezone(DhakaTime::TZ),
                DateTimePicker::make('ended_at')->label('কখন শেষ করলেন')->native(false)->seconds(false)->timezone(DhakaTime::TZ)
                    ->helperText('এখনো শেষ না হলে খালি করে দিন।'),
                TextInput::make('spent')->label('আসলে কত সময় লাগল')->placeholder('যেমন ৪৫মি, ১ঘ ৩০মি, 45m, 1h 30m')
                    ->rule(fn () => fn (string $attribute, $value, \Closure $fail) => filled($value) && StaffTasks::parseMinutes($value) === null ? $fail('সময়টা এভাবে লিখুন: ৪৫মি, ১ঘ ৩০মি, 45m বা 1h 30m') : null),
            ])
            ->action(function (StaffTask $t, array $data) {
                $start = filled($data['started_at'] ?? null) ? Carbon::parse($data['started_at'], 'UTC') : null;
                $end = filled($data['ended_at'] ?? null) ? Carbon::parse($data['ended_at'], 'UTC') : null;
                if ($start && $end && $end->lt($start)) {
                    Notification::make()->title('শেষের সময় শুরুর আগে হতে পারে না')->danger()->send();

                    return;
                }
                $t->forceFill(['started_at' => $start, 'ended_at' => $end, 'spent_minutes' => StaffTasks::parseMinutes($data['spent'] ?? null)])->save();
                Notification::make()->title('সময় রাখা হয়েছে')->success()->send();
            });
    }

    /** Status, how far, a line — the person's update (an admin can use it too). */
    public static function updateAction(): Action
    {
        return Action::make('update')->label('আপডেট দিন')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
            ->modalHeading(fn (StaffTask $t) => Order::banglaDigits($t->position).'. '.$t->title)
            ->fillForm(fn (StaffTask $t) => ['status' => $t->status->value === 'todo' ? 'doing' : $t->status->value, 'progress' => (string) max(10, $t->progress)])
            ->schema([
                Select::make('status')->label('অবস্থা')->required()->selectablePlaceholder(false)->live()
                    ->options(collect(StaffTaskStatus::cases())->reject(fn ($s) => $s === StaffTaskStatus::Dropped)->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                Select::make('progress')->label('কতটা হলো')->selectablePlaceholder(false)
                    ->options(collect(range(0, 90, 10))->mapWithKeys(fn ($p) => [(string) $p => Order::banglaDigits($p).'%']))
                    ->visible(fn ($get) => $get('status') === 'doing'),
                Textarea::make('note')->label('কী হলো, কী বাকি (ঐচ্ছিক)')->rows(3)->maxLength(1000),
            ])
            ->action(fn (StaffTask $t, array $data) => StaffTasks::update($t, auth()->user(), StaffTaskStatus::from($data['status']), (int) ($data['progress'] ?? 0), $data['note'] ?? null));
    }

    public static function historyAction(): Action
    {
        return Action::make('history')->label('ইতিহাস')->icon(Heroicon::OutlinedClock)->color('gray')
            ->modalHeading(fn (StaffTask $t) => $t->title)->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ')
            ->modalContent(function (StaffTask $t) {
                // the task and every day it was carried from
                $ids = [$t->id];
                for ($p = $t; $p?->carried_from_id; $p = StaffTask::find($p->carried_from_id)) {
                    $ids[] = $p->carried_from_id;
                }
                $rows = StaffTaskUpdate::whereIn('staff_task_id', $ids)->with('user')->latest('id')->get();
                $html = '<p style="font-size:.875rem;color:rgb(107 114 128)">দেওয়া হয়েছিল '.e(BnDate::day($t->first_day)).'</p>';
                $html .= $rows->isEmpty() ? '<p style="margin-top:.75rem">এখনো কোনো আপডেট নেই।</p>' : '<ul style="margin-top:.75rem;display:grid;gap:.6rem">'.$rows->map(fn (StaffTaskUpdate $u) => '<li><b>'.e($u->status->label()).($u->status === StaffTaskStatus::Doing ? ' '.e(Order::banglaDigits($u->progress)).'%' : '').'</b> · <span style="color:rgb(107 114 128)">'.e(BnDate::dayTime($u->created_at)).' · '.e($u->user?->name ?? '').'</span>'.($u->note ? '<br>'.e($u->note) : '').'</li>')->implode('').'</ul>';

                return new HtmlString($html);
            });
    }
}
