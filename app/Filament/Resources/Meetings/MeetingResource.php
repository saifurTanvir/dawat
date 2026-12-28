<?php

namespace App\Filament\Resources\Meetings;

use App\Enums\MeetingKind;
use App\Enums\MeetingStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Meetings\Pages\CreateMeeting;
use App\Filament\Resources\Meetings\Pages\EditMeeting;
use App\Filament\Resources\Meetings\Pages\ListMeetings;
use App\Filament\Resources\Meetings\Pages\ViewMeeting;
use App\Models\Meeting;
use App\Models\Order;
use App\Models\User;
use App\Services\Staff\Meetings;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use App\Support\DhakaTime;
use App\Support\ShareText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * F246 (owner, 28 Dec): Dawat's meetings — when, who, agenda, minutes, decisions, files, and the
 * to-dos that go to the team's task lists. Only the people in a meeting see it (and admins); admins
 * and whoever made it change it.
 */
class MeetingResource extends Resource
{
    use InAdminMenu;

    protected static ?string $model = Meeting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'মিটিং ও পরিকল্পনা';

    protected static ?string $modelLabel = 'মিটিং';

    protected static ?string $pluralModelLabel = 'মিটিং';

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
        return $record instanceof Meeting && $record->canSee(auth()->user());
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Meeting && $record->canEdit(auth()->user());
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
            Section::make('মিটিং')->columns(2)->schema([
                TextInput::make('title')->label('কী নিয়ে')->required()->maxLength(200)->columnSpanFull()->placeholder('যেমন: বাড্ডার গ্রাহক বাড়ানো'),
                DateTimePicker::make('starts_at')->label('কখন')->required()->native(false)->seconds(false)->timezone(DhakaTime::TZ)->default(now()),
                Select::make('kind')->label('ধরন')->options(MeetingKind::class)->default(MeetingKind::Team->value)->required()->selectablePlaceholder(false),
                TextInput::make('place')->label('কোথায়')->maxLength(200)->placeholder('অফিস, ফোনে, গুগল মিট…'),
                Select::make('status')->label('অবস্থা')->options(MeetingStatus::class)->default(MeetingStatus::Planned->value)->required()->selectablePlaceholder(false),
                Select::make('attendees')->label('টিমের কে কে থাকবেন')->relationship('attendees', 'name')->multiple()->preload()
                    ->options($team)->columnSpanFull()
                    ->helperText('শুধু এঁরা (আর অ্যাডমিন) এই মিটিং দেখবেন; মিটিংয়ের আধা ঘণ্টা আগে পুশ পাবেন।'),
                TextInput::make('guests')->label('বাইরের কেউ (নাম)')->maxLength(500)->columnSpanFull()->placeholder('যেমন: রহিমা আপা (গৃহিণী), ABC অফিসের HR'),
            ]),
            Section::make('আলোচ্য বিষয়')->description('মিটিংয়ের আগে লিখে রাখুন')->schema([
                Textarea::make('agenda')->hiddenLabel()->rows(4)->placeholder("১. গত সপ্তাহের অভিযোগ\n২. নতুন অফিস"),
            ]),
            Section::make('মিনিটস')->description('কী কথা হলো')->schema([
                Textarea::make('minutes')->hiddenLabel()->rows(6),
            ]),
            Section::make('সিদ্ধান্ত')->schema([
                Repeater::make('decisions')->hiddenLabel()->simple(TextInput::make('text')->required()->maxLength(500))
                    ->addActionLabel('সিদ্ধান্ত যোগ করুন')->defaultItems(0)->reorderable(),
            ]),
            Section::make('করণীয়')->description('কে কী করবেন, কবের মধ্যে — "কাজে পাঠান" চাপলে তাঁর "আমার কাজ"-এ যাবে')->schema([
                Repeater::make('actions')->hiddenLabel()->relationship()->orderColumn('position')->defaultItems(0)
                    ->addActionLabel('করণীয় যোগ করুন')->columns(4)
                    ->schema([
                        TextInput::make('title')->label('কী করতে হবে')->required()->maxLength(500)->columnSpan(4),
                        Select::make('user_id')->label('কে')->options($team)->searchable()->columnSpan(2),
                        TextInput::make('estimate')->label('আনুমানিক সময়')->placeholder('যেমন ১ঘ')->rule($minutes)
                            ->afterStateHydrated(fn ($component, $record) => $component->state($record?->estimate_minutes ? StaffTasks::short($record->estimate_minutes) : null)),
                        DatePicker::make('due_on')->label('কবের মধ্যে')->native(false),
                        Placeholder::make('sent')->hiddenLabel()->columnSpan(4)
                            ->content(fn ($record) => ($now = StaffTasks::latest($record?->staff_task_id)) ? new HtmlString('✅ কাজে পাঠানো হয়েছে · এখন: <b>'.e($now->status->label()).'</b>') : null)
                            ->visible(fn ($record) => (bool) $record?->staff_task_id),
                    ])
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => self::actionData($data))
                    ->mutateRelationshipDataBeforeSaveUsing(fn (array $data) => self::actionData($data))
                    ->itemLabel(fn (array $state) => $state['title'] ?? null),
            ]),
            Section::make('ফাইল ও ছবি')->collapsed()->schema([
                FileUpload::make('files')->hiddenLabel()->multiple()->disk('local')->directory('meetings')->visibility('private')
                    ->maxFiles(10)->maxSize(10240)->acceptedFileTypes(['image/*', 'application/pdf'])
                    ->downloadable()->openable()->helperText('ছবি বা PDF, প্রতিটা ১০ MB পর্যন্ত। শুধু মিটিংয়ের লোকেরা দেখবেন।'),
            ]),
        ]);
    }

    /** A to-do's "১ঘ" becomes minutes. */
    public static function actionData(array $data): array
    {
        $data['estimate_minutes'] = StaffTasks::parseMinutes($data['estimate'] ?? null);
        unset($data['estimate'], $data['sent']);

        return $data;
    }

    /** "করণীয় কাজে পাঠান" and "মিনিটস পাঠান", for the view and edit pages. */
    public static function meetingActions(): array
    {
        return [
            ShareText::action(fn (Meeting $m) => ShareText::meeting($m)),
            Action::make('sendActions')->label('করণীয় কাজে পাঠান')->icon(Heroicon::OutlinedPaperAirplane)->color('success')
                ->visible(fn (Meeting $record) => $record->canEdit(auth()->user()) && $record->actions()->whereNull('staff_task_id')->whereNotNull('user_id')->exists())
                ->requiresConfirmation()->modalDescription('যাঁর নাম দেওয়া আছে, প্রতিটা করণীয় আজকের তারিখে তাঁর "আমার কাজ"-এ যাবে — আনুমানিক সময় আর শেষ তারিখসহ। উনি পুশ পাবেন।')
                ->action(function (Meeting $record) {
                    $n = Meetings::sendActions($record, auth()->user());
                    Notification::make()->title(Order::banglaDigits($n).'টা করণীয় কাজে পাঠানো হয়েছে')->success()->send();
                }),
            Action::make('sendMinutes')->label(fn (Meeting $record) => $record->minutes_sent_at ? 'মিনিটস আবার জানান' : 'মিনিটস জানান')
                ->icon(Heroicon::OutlinedBellAlert)->color('gray')
                ->visible(fn (Meeting $record) => $record->canEdit(auth()->user()) && filled($record->minutes))
                ->requiresConfirmation()->modalDescription('মিটিংয়ের সবাই "মিনিটস এসেছে" পুশ পাবেন। মিটিং "হয়েছে" হয়ে যাবে।')
                ->action(function (Meeting $record) {
                    if ($record->status === MeetingStatus::Planned) {
                        $record->forceFill(['status' => MeetingStatus::Done])->save();
                    }
                    $n = Meetings::sendMinutes($record, auth()->user());
                    Notification::make()->title(Order::banglaDigits($n).' জনকে জানানো হয়েছে')->success()->send();
                }),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('title')->label('মিটিং')->weight('semibold')->wrap()
                    ->description(fn (Meeting $m) => trim($m->kind->getLabel().($m->place ? ' · '.$m->place : ''))),
                TextColumn::make('starts_at')->label('কখন')->formatStateUsing(fn (Meeting $m) => BnDate::dayTime($m->starts_at))->sortable(),
                TextColumn::make('status')->label('অবস্থা')->badge(),
                TextColumn::make('people')->label('কে কে')->wrap()
                    ->state(fn (Meeting $m) => $m->attendees->map(fn (User $u) => $u->name ?: $u->phone)->implode(', ') ?: null),
                TextColumn::make('todo')->label('করণীয়')->state(fn (Meeting $m) => Meetings::actionsLine($m)),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['attendees', 'actions.task']))
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMeetings::route('/'),
            'create' => CreateMeeting::route('/create'),
            'view' => ViewMeeting::route('/{record}'),
            'edit' => EditMeeting::route('/{record}/edit'),
        ];
    }
}
