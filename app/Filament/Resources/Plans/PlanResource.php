<?php

namespace App\Filament\Resources\Plans;

use App\Enums\PlanStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Plans\Pages\ViewPlan;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanStep;
use App\Models\User;
use App\Services\Staff\Plans;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use App\Support\ShareText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * F247 (owner, 28 Dec): Dawat's plans — a goal, dates, who leads it, and its steps with dates and
 * people; steps can go to the team's task lists. Admins, the lead, the step people and the maker see it.
 */
class PlanResource extends Resource
{
    use InAdminMenu;

    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'মিটিং ও পরিকল্পনা';

    protected static ?string $modelLabel = 'পরিকল্পনা';

    protected static ?string $pluralModelLabel = 'পরিকল্পনা';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Plan && $record->canSee(auth()->user());
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Plan && $record->canEdit(auth()->user());
    }

    public static function canDelete(Model $record): bool
    {
        return static::canEdit($record);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        $team = fn () => StaffTasks::team()->mapWithKeys(fn (User $u) => [$u->id => $u->name ?: $u->phone]);
        $minutes = fn () => fn (string $attribute, $value, \Closure $fail) => filled($value) && StaffTasks::parseMinutes($value) === null ? $fail('সময়টা এভাবে লিখুন: ৩০মি, ১ঘ ৩০মি, 30m বা 1h 30m') : null;

        return $schema->components([
            Section::make('পরিকল্পনা')->columns(2)->schema([
                TextInput::make('title')->label('কী')->required()->maxLength(200)->columnSpanFull()->placeholder('যেমন: বাড্ডায় ৩০ জন গ্রাহক'),
                Textarea::make('goal')->label('লক্ষ্য — শেষে কী হলে সফল')->rows(2)->columnSpanFull(),
                DatePicker::make('starts_on')->label('শুরু')->native(false)->default(fn () => StaffTasks::today()),
                DatePicker::make('ends_on')->label('শেষ করতে হবে')->native(false)->afterOrEqual('starts_on'),
                Select::make('lead_id')->label('দায়িত্বে কে')->options($team)->searchable(),
                Select::make('status')->label('অবস্থা')->options(PlanStatus::class)->default(PlanStatus::Active->value)->required()->selectablePlaceholder(false),
                Textarea::make('notes')->label('নোট')->rows(4)->columnSpanFull(),
            ]),
            Section::make('ধাপ')->description('প্রতিটা ধাপের তারিখ আর কে করবেন — "ধাপগুলো কাজে পাঠান" চাপলে তাঁর "আমার কাজ"-এ যাবে')->schema([
                Repeater::make('steps')->hiddenLabel()->relationship()->orderColumn('position')->defaultItems(0)
                    ->addActionLabel('ধাপ যোগ করুন')->columns(4)
                    ->schema([
                        TextInput::make('title')->label('ধাপ')->required()->maxLength(500)->columnSpan(4),
                        Select::make('user_id')->label('কে')->options($team)->searchable(),
                        DatePicker::make('due_on')->label('কবের মধ্যে')->native(false),
                        TextInput::make('estimate')->label('আনুমানিক সময়')->placeholder('যেমন ২ঘ বা 2h')->rule($minutes)
                            ->afterStateHydrated(fn ($component, $record) => $component->state($record?->estimate_minutes ? StaffTasks::short($record->estimate_minutes) : null)),
                        Toggle::make('done')->label('শেষ')->inline(false)
                            ->afterStateHydrated(fn ($component, $record) => $component->state((bool) $record?->done_at)),
                        Placeholder::make('sent')->hiddenLabel()->columnSpan(4)
                            ->content(fn ($record) => ($now = StaffTasks::latest($record?->staff_task_id)) ? new HtmlString('✅ কাজে পাঠানো হয়েছে · এখন: <b>'.e($now->status->label()).'</b>') : null)
                            ->visible(fn ($record) => (bool) $record?->staff_task_id),
                    ])
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => self::stepData($data, null))
                    ->mutateRelationshipDataBeforeSaveUsing(fn (array $data, $record) => self::stepData($data, $record))
                    ->itemLabel(fn (array $state) => $state['title'] ?? null),
            ]),
        ]);
    }

    public static function stepData(array $data, ?PlanStep $step): array
    {
        $data['estimate_minutes'] = StaffTasks::parseMinutes($data['estimate'] ?? null);
        $data['done_at'] = ! empty($data['done']) ? ($step?->done_at ?? now()) : null;
        unset($data['estimate'], $data['done'], $data['sent']);

        return $data;
    }

    public static function planActions(): array
    {
        return [
            ShareText::action(fn (Plan $p) => ShareText::plan($p)),
            Action::make('sendSteps')->label('ধাপগুলো কাজে পাঠান')->icon(Heroicon::OutlinedPaperAirplane)->color('success')
                ->visible(fn (Plan $record) => $record->canEdit(auth()->user()) && $record->steps()->whereNull('staff_task_id')->whereNull('done_at')->whereNotNull('user_id')->exists())
                ->requiresConfirmation()->modalDescription('যাঁর নাম দেওয়া আছে, শেষ না হওয়া প্রতিটা ধাপ আজকের তারিখে তাঁর "আমার কাজ"-এ যাবে — আনুমানিক সময় আর তারিখসহ। উনি পুশ পাবেন।')
                ->action(function (Plan $record) {
                    $n = Plans::sendSteps($record, auth()->user());
                    Notification::make()->title(Order::banglaDigits($n).'টা ধাপ কাজে পাঠানো হয়েছে')->success()->send();
                }),
        ];
    }

    /** "৩/৫ ধাপ · ৬০%", red when a step is late. */
    public static function progressHtml(Plan $p): HtmlString
    {
        $pr = $p->progress();
        $late = $p->steps->filter->isLate()->count();
        $bar = '<div style="height:.35rem;border-radius:999px;background:rgb(229 231 235);margin-top:.3rem;width:9rem;overflow:hidden"><span style="display:block;height:100%;width:'.$pr['percent'].'%;background:rgb(22 163 74)"></span></div>';
        $text = $pr['total'] ? Order::banglaDigits($pr['done']).'/'.Order::banglaDigits($pr['total']).' ধাপ · '.Order::banglaDigits($pr['percent']).'%' : 'এখনো ধাপ নেই';

        return new HtmlString(e($text).($late ? ' · <span style="color:rgb(220 38 38);font-weight:600">'.e(Order::banglaDigits($late)).'টা ধাপ দেরি</span>' : '').($pr['total'] ? $bar : ''));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('ends_on')
            ->columns([
                TextColumn::make('title')->label('পরিকল্পনা')->weight('semibold')->wrap()
                    ->description(fn (Plan $p) => $p->lead ? 'দায়িত্বে '.($p->lead->name ?: $p->lead->phone) : null),
                TextColumn::make('status')->label('অবস্থা')->badge(),
                TextColumn::make('when')->label('সময়')
                    ->state(fn (Plan $p) => trim(($p->starts_on ? BnDate::day($p->starts_on) : '').($p->ends_on ? ' → '.BnDate::day($p->ends_on) : '')) ?: null)
                    ->color(fn (Plan $p) => $p->ends_on && in_array($p->status, [PlanStatus::Draft, PlanStatus::Active], true) && $p->ends_on->toDateString() < StaffTasks::today() ? 'danger' : null),
                TextColumn::make('progress')->label('কতদূর')->html()->state(fn (Plan $p) => self::progressHtml($p)),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'steps']))
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlans::route('/'),
            'create' => CreatePlan::route('/create'),
            'view' => ViewPlan::route('/{record}'),
            'edit' => EditPlan::route('/{record}/edit'),
        ];
    }
}
