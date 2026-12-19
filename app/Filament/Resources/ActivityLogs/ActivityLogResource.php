<?php

namespace App\Filament\Resources\ActivityLogs;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Support\FeatureGate;
use App\Models\ActivityLog;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** F201 (owner, 16 Dec): every login and every change made by staff — admins only. */
class ActivityLogResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu; // not in AdminFeatures::PARTS → admins only

    protected static ?string $model = ActivityLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'নিরাপত্তা';

    protected static ?string $navigationLabel = 'কাজের লগ';

    protected static ?string $modelLabel = 'লগ';

    protected static ?string $pluralModelLabel = 'কাজের লগ';

    protected static ?string $slug = 'activity-log';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->poll('60s')
            ->columns([
                TextColumn::make('created_at')->label('কখন')->dateTime('d M, h:i:s A', 'Asia/Dhaka')->sortable(),
                TextColumn::make('who')->label('কে')->description(fn (ActivityLog $record) => $record->role)->searchable(),
                TextColumn::make('event')->label('কী')->badge()
                    ->formatStateUsing(fn ($state) => ActivityLog::EVENTS[$state][0] ?? $state)
                    ->color(fn ($state) => ActivityLog::EVENTS[$state][1] ?? 'gray'),
                TextColumn::make('label')->label('কোথায় / কোনটা')->wrap()->searchable()
                    ->formatStateUsing(fn (ActivityLog $record) => trim(($record->subject_type ? $record->subject_type.' — ' : '').($record->label ?? '')))
                    ->description(fn (ActivityLog $record) => $record->event === 'updated' && $record->changes
                        ? collect($record->changes)->map(fn ($v, $k) => $k.': '.self::show($v[0] ?? null).' → '.self::show($v[1] ?? null))->take(4)->implode(' · ')
                        : null)
                    ->placeholder(fn (ActivityLog $record) => $record->path),
                TextColumn::make('device')->label('ডিভাইস')->description(fn (ActivityLog $record) => $record->ip)->toggleable(),
                TextColumn::make('path')->label('পাতা')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('user_id')->label('কে')->searchable()
                    ->options(fn () => User::query()->whereIn('id', ActivityLog::query()->select('user_id')->distinct())->pluck('name', 'id')->all()),
                SelectFilter::make('event')->label('কী')->multiple()
                    ->options(collect(ActivityLog::EVENTS)->map(fn ($e) => $e[0])->all()),
                SelectFilter::make('subject_type')->label('কিসে')
                    ->options(fn () => ActivityLog::query()->whereNotNull('subject_type')->distinct()->orderBy('subject_type')->pluck('subject_type', 'subject_type')->all()),
                Filter::make('day')->label('তারিখ')
                    ->schema([DatePicker::make('from')->label('থেকে'), DatePicker::make('to')->label('পর্যন্ত')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d, 'Asia/Dhaka')->startOfDay()->utc()))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d, 'Asia/Dhaka')->endOfDay()->utc()))),
            ])
            ->recordActions([
                Action::make('details')->label('বিস্তারিত')->icon(Heroicon::OutlinedEye)
                    ->visible(fn (ActivityLog $record) => filled($record->changes))
                    ->modalHeading('কী বদলেছে')->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ')
                    ->modalContent(fn (ActivityLog $record) => new HtmlString('<table style="width:100%;font-size:13px">'.collect($record->changes)->map(fn ($v, $k) => '<tr><td style="padding:4px 8px;opacity:.7">'.e($k).'</td><td style="padding:4px 8px">'
                        .(is_array($v) && array_is_list($v) && count($v) === 2 ? e(self::show($v[0])).' → <b>'.e(self::show($v[1])).'</b>' : e(self::show($v))).'</td></tr>')->implode('').'</table>')),
            ]);
    }

    public static function show(mixed $v): string
    {
        return $v === null || $v === '' ? '—' : (is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE));
    }

    public static function getPages(): array
    {
        return ['index' => ListActivityLogs::route('/')];
    }
}
