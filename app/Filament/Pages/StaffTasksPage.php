<?php

namespace App\Filament\Pages;

use App\Enums\StaffTaskStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Concerns\StaffTaskTabs;
use App\Filament\Resources\StaffTaskRepeats\StaffTaskRepeatResource;
use App\Filament\Support\StaffTaskColumns;
use App\Models\Order;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Owner (24 Dec): the admin's board of the team's tasks — give each person a numbered list for the day,
 * see who is online and for how long, where every task stands, and the ones carried from earlier days (red).
 * Any earlier day can be opened again. Admins only.
 */
class StaffTasksPage extends Page implements HasTable
{
    use InAdminMenu;
    use InteractsWithTable;
    use StaffTaskTabs;

    protected string $view = 'filament.pages.staff-tasks';

    protected static ?string $slug = 'staff-tasks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'আজকের কাজ';

    protected static ?string $navigationLabel = 'টিমের কাজ';

    protected static ?string $title = 'টিমের কাজ';

    #[Url]
    public ?string $day = null;

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public function mount(): void
    {
        StaffTasks::carryForward();
        $this->day = $this->theDay();
    }

    public function theDay(): string
    {
        try {
            return $this->day ? Carbon::parse($this->day)->toDateString() : StaffTasks::today();
        } catch (\Throwable) {
            return StaffTasks::today();
        }
    }

    public function getSubheading(): ?string
    {
        $d = $this->theDay();

        return ($d === StaffTasks::today() ? 'আজ, ' : '').BnDate::day($d).' · লাল = আগের দিনের শেষ না হওয়া কাজ, আজকের তালিকায় এসেছে';
    }

    /** @return Collection<int, array> */
    public function board(): Collection
    {
        return StaffTasks::board($this->theDay());
    }

    protected function getHeaderActions(): array
    {
        $d = Carbon::parse($this->theDay());

        return [
            Action::make('assign')->label('কাজ দিন')->icon(Heroicon::OutlinedPlus)
                ->schema([
                    Select::make('user_id')->label('কাকে')->required()->searchable()
                        ->options(fn () => StaffTasks::team()->mapWithKeys(fn (User $u) => [$u->id => $u->name ?: $u->phone])),
                    DatePicker::make('day')->label('কোন দিনের')->native(false)->required()->default(fn () => $this->theDay()),
                    Textarea::make('lines')->label('কাজগুলো — প্রতি লাইনে একটা')->required()->rows(6)
                        ->placeholder("১. গতকালের অভিযোগগুলো ফোন করে মেটানো\n২. নতুন ৫ জন গৃহিণীর পিন নেওয়া\n৩. বাড্ডার লিডে ফোন")
                        ->helperText('নম্বর লিখলেও হবে, না লিখলেও হবে — ক্রম ঠিক থাকবে। আগের কাজের পরে যোগ হয়।'),
                    Textarea::make('details')->label('বিস্তারিত (ঐচ্ছিক — সবগুলো কাজে যাবে)')->rows(3),
                    // F245: agreed with the person before giving the work
                    TextInput::make('estimate')->label('আনুমানিক সময় (প্রতিটা কাজের, ঐচ্ছিক)')->placeholder('যেমন ৩০মি, ১ঘ ৩০মি, 30m, 1h 30m')
                        ->helperText('কোনো কাজের আলাদা সময় হলে লাইনের শেষে লিখুন, যেমন "লিফলেট প্রিন্ট — ১ঘ"।')
                        ->rule(fn () => fn (string $attribute, $value, \Closure $fail) => filled($value) && StaffTasks::parseMinutes($value) === null ? $fail('সময়টা এভাবে লিখুন: ৩০মি, ১ঘ ৩০মি, 30m বা 1h 30m') : null),
                    ...self::deadlineFields(fn () => $this->theDay()),
                ])
                ->action(function (array $data) {
                    [$due, $ongoing] = self::deadlineOf($data);
                    $tasks = StaffTasks::assign(User::findOrFail($data['user_id']), Carbon::parse($data['day'])->toDateString(), $data['lines'], auth()->user(), $data['details'] ?? null,
                        StaffTasks::parseMinutes($data['estimate'] ?? null), $due, $ongoing);
                    Notification::make()->title(Order::banglaDigits($tasks->count()).'টা কাজ দেওয়া হয়েছে')->body('উনি পুশ নোটিফিকেশন পাবেন, আর "আমার কাজ"-এ দেখবেন।')->success()->send();
                }),
            Action::make('repeats')->label('নিয়মিত কাজ')->icon(Heroicon::OutlinedArrowPath)->color('gray')->url(StaffTaskRepeatResource::getUrl()),
            Action::make('prev')->label('আগের দিন')->icon(Heroicon::OutlinedChevronLeft)->color('gray')->url(static::getUrl(['day' => $d->copy()->subDay()->toDateString()])),
            Action::make('today')->label('আজ')->color('gray')->url(static::getUrl())->visible($this->theDay() !== StaffTasks::today()),
            Action::make('next')->label('পরের দিন')->icon(Heroicon::OutlinedChevronRight)->color('gray')->url(static::getUrl(['day' => $d->copy()->addDay()->toDateString()])),
            Action::make('pick')->label('তারিখ')->icon(Heroicon::OutlinedCalendar)->color('gray')
                ->schema([DatePicker::make('day')->label('দিন')->native(false)->required()->default(fn () => $this->theDay())])
                ->action(fn (array $data) => $this->redirect(static::getUrl(['day' => Carbon::parse($data['day'])->toDateString()]))),
        ];
    }

    /**
     * F248: a task is due by a date or ongoing (চলমান). The date starts as the task's day.
     *
     * @param  \Closure(): string  $day
     */
    public static function deadlineFields(\Closure $day): array
    {
        return [
            Radio::make('deadline')->label('শেষ তারিখ')->inline()->default('due')->live()
                ->options(['due' => 'শেষ তারিখ আছে', 'ongoing' => 'চলমান কাজ (শেষ তারিখ নেই)']),
            DatePicker::make('due_on')->label('কবের মধ্যে শেষ করতে হবে')->native(false)->default($day)
                ->visible(fn ($get) => $get('deadline') !== 'ongoing'),
        ];
    }

    /** @return array{0: ?string, 1: bool} due date, ongoing */
    public static function deadlineOf(array $data): array
    {
        if (($data['deadline'] ?? 'due') === 'ongoing') {
            return [null, true];
        }

        return [filled($data['due_on'] ?? null) ? Carbon::parse($data['due_on'])->toDateString() : null, false];
    }

    protected function dayTasks(): Builder
    {
        return StaffTask::query()->whereDate('day', $this->theDay());
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->showTasks($this->dayTasks()->with('user')))
            ->defaultGroup(Group::make('user.name')->label('')->collapsible())
            ->defaultSort('position')
            ->paginated(false)
            ->emptyStateHeading('এই দিনে কাউকে কাজ দেওয়া হয়নি')->emptyStateDescription('ওপরে "কাজ দিন" চাপুন।')
            ->columns(StaffTaskColumns::columns())
            ->recordActions([
                ActionGroup::make([
                    StaffTaskColumns::historyAction(),
                    StaffTaskColumns::updateAction()->label('অবস্থা বদলান'),
                    Action::make('edit')->label('লেখা বদলান')->icon(Heroicon::OutlinedPencil)
                        ->fillForm(fn (StaffTask $t) => ['title' => $t->title, 'details' => $t->details, 'position' => $t->position,
                            'estimate' => $t->estimate_minutes ? StaffTasks::short($t->estimate_minutes) : null,
                            'deadline' => $t->ongoing ? 'ongoing' : 'due', 'due_on' => $t->due_on?->toDateString()])
                        ->schema([
                            TextInput::make('title')->label('কাজ')->required()->maxLength(500),
                            Textarea::make('details')->label('বিস্তারিত')->rows(2),
                            TextInput::make('position')->label('ক্রম (নম্বর)')->numeric()->integer()->minValue(1)->maxValue(99)->required(),
                            TextInput::make('estimate')->label('আনুমানিক সময়')->placeholder('যেমন ৩০মি, ১ঘ ৩০মি, 30m, 1h 30m')
                                ->rule(fn () => fn (string $attribute, $value, \Closure $fail) => filled($value) && StaffTasks::parseMinutes($value) === null ? $fail('সময়টা এভাবে লিখুন: ৩০মি, ১ঘ ৩০মি, 30m বা 1h 30m') : null),
                            ...self::deadlineFields(fn () => $this->theDay()),
                        ])
                        ->action(function (StaffTask $t, array $data) {
                            [$due, $ongoing] = self::deadlineOf($data);
                            $t->update([
                                'title' => $data['title'], 'details' => $data['details'] ?? null, 'position' => $data['position'],
                                'estimate_minutes' => StaffTasks::parseMinutes($data['estimate'] ?? null), 'due_on' => $due, 'ongoing' => $ongoing,
                            ]);
                        }),
                    // F248: the same task for others, or for another day
                    Action::make('copy')->label('কপি করুন')->icon(Heroicon::OutlinedDocumentDuplicate)
                        ->schema([
                            Select::make('user_ids')->label('কাকে কাকে')->multiple()->required()->searchable()
                                ->options(fn () => StaffTasks::team()->mapWithKeys(fn (User $u) => [$u->id => $u->name ?: $u->phone]))
                                ->default(fn (StaffTask $record) => [$record->user_id]),
                            DatePicker::make('day')->label('কোন দিনের')->native(false)->required()->default(fn () => StaffTasks::today()),
                        ])
                        ->modalDescription('কাজ, বিস্তারিত, আনুমানিক সময় আর শেষ তারিখ সঙ্গে যাবে; নতুন কাজ "শুরু হয়নি" থেকে শুরু হবে।')
                        ->action(function (StaffTask $record, array $data) {
                            $n = StaffTasks::copy($record, array_map('intval', $data['user_ids']), Carbon::parse($data['day'])->toDateString(), auth()->user());
                            Notification::make()->title(Order::banglaDigits($n).'টা কপি দেওয়া হয়েছে')->success()->send();
                        }),
                    StaffTaskColumns::timeAction()->label('সময় (কাজের লোকের হয়ে)'),
                    Action::make('drop')->label('বাদ দিন')->icon(Heroicon::OutlinedXMark)->color('danger')->requiresConfirmation()
                        ->modalDescription('কাজটা এই দিনের তালিকা থেকে উঠে যাবে, পরের দিনেও আসবে না। আগের দিনগুলোর ইতিহাস থাকবে।')
                        ->action(fn (StaffTask $t) => $t->carried_from_id || $t->updates()->exists() ? StaffTasks::update($t, auth()->user(), StaffTaskStatus::Dropped, null, 'অ্যাডমিন বাদ দিলেন') : $t->delete()),
                ]),
            ]);
    }
}
