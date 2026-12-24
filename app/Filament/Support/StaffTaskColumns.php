<?php

namespace App\Filament\Support;

use App\Enums\StaffTaskStatus;
use App\Models\Order;
use App\Models\StaffTask;
use App\Models\StaffTaskUpdate;
use App\Services\Staff\StaffTasks;
use App\Support\BnDate;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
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
                Split::make([
                    TextColumn::make('status')->badge()->grow(false)
                        ->formatStateUsing(fn (StaffTask $t) => $t->status->label().($t->status === StaffTaskStatus::Doing ? ' · '.Order::banglaDigits($t->progress).'%' : '')),
                    TextColumn::make('carried')->badge()->color('danger')->grow(false)
                        ->state(fn (StaffTask $t) => $t->isCarried() ? 'আগের দিনের · '.Order::banglaDigits($t->daysLate()).' দিন ধরে' : null)
                        ->tooltip(fn (StaffTask $t) => $t->isCarried() ? 'প্রথম দেওয়া হয়েছিল '.BnDate::day($t->first_day) : null),
                ])->extraAttributes(['style' => 'margin-top:.35rem']),
                TextColumn::make('note')->wrap()->size('sm')->color('gray')
                    ->formatStateUsing(fn (StaffTask $t, $state) => '💬 '.$state.($t->status_at ? ' · '.StaffTasks::clock($t->status_at) : '')),
            ])->space(1),
        ];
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
