<?php

namespace App\Filament\Resources\StaffTaskRepeats;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\StaffTaskRepeats\Pages\ManageStaffTaskRepeats;
use App\Models\Order;
use App\Models\StaffTaskRepeat;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use App\Support\AdminFeatures;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * F248 (owner, 28 Dec): team tasks that come back by themselves — which days, and once a day or
 * every few hours. Each time it comes it is a new task in the person's "আমার কাজ", with a push.
 * Admins only, like giving tasks.
 */
class StaffTaskRepeatResource extends Resource
{
    use InAdminMenu;

    protected static ?string $model = StaffTaskRepeat::class;

    protected static ?string $slug = 'staff-task-repeats';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'আজকের কাজ';

    protected static ?string $modelLabel = 'নিয়মিত কাজ';

    protected static ?string $pluralModelLabel = 'নিয়মিত কাজ';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public static function form(Schema $schema): Schema
    {
        $minutes = fn () => fn (string $attribute, $value, \Closure $fail) => filled($value) && StaffTasks::parseMinutes($value) === null ? $fail('সময়টা এভাবে লিখুন: ৩০মি, ১ঘ ৩০মি, 30m বা 1h 30m') : null;

        return $schema->components([
            Section::make('কাজ')->columns(2)->schema([
                Select::make('user_id')->label('কাকে')->required()->searchable()
                    ->options(fn () => StaffTasks::team()->mapWithKeys(fn (User $u) => [$u->id => $u->name ?: $u->phone])),
                TextInput::make('estimate')->label('আনুমানিক সময় (প্রতিবারের)')->placeholder('যেমন ১৫মি বা 15m')->rule($minutes)
                    ->afterStateHydrated(fn ($component, $record) => $component->state($record?->estimate_minutes ? StaffTasks::short($record->estimate_minutes) : null)),
                TextInput::make('title')->label('কী কাজ')->required()->maxLength(400)->columnSpanFull()->placeholder('যেমন: Messenger-এর অপেক্ষমাণ চ্যাট দেখা'),
                Textarea::make('details')->label('বিস্তারিত')->rows(2)->columnSpanFull(),
            ]),
            Section::make('কোন দিন')->columns(2)->schema([
                Radio::make('days')->label('')->default('daily')->live()->columnSpanFull()
                    ->options(['daily' => 'প্রতিদিন', 'weekdays' => 'কয়েকটা বার বেছে', 'every' => 'কয়েক দিন পরপর']),
                CheckboxList::make('weekdays')->label('কোন কোন বার')->options(StaffTaskRepeat::WEEKDAYS)->columns(4)->columnSpanFull()
                    ->default(['0', '1', '2', '3', '4'])->visible(fn ($get) => $get('days') === 'weekdays')->required(fn ($get) => $get('days') === 'weekdays'),
                TextInput::make('every_days')->label('প্রতি কত দিন পরপর')->numeric()->integer()->minValue(2)->maxValue(60)->default(2)
                    ->visible(fn ($get) => $get('days') === 'every')->required(fn ($get) => $get('days') === 'every'),
                DatePicker::make('starts_on')->label('কবে থেকে')->native(false)->required()->default(fn () => StaffTasks::today()),
                DatePicker::make('ends_on')->label('কবে পর্যন্ত (ঐচ্ছিক)')->native(false)->afterOrEqual('starts_on'),
            ]),
            // a clock time of the day in Dhaka, kept as typed (no UTC shift)
            Section::make('সেদিন কখন')->columns(3)->schema([
                Radio::make('times')->label('')->default('once')->live()->columnSpanFull()
                    ->options(['once' => 'দিনে একবার', 'hourly' => 'কয়েক ঘণ্টা পরপর']),
                TimePicker::make('at')->label('কয়টায়')->seconds(false)->timezone('UTC')->default('10:00')
                    ->visible(fn ($get) => $get('times') !== 'hourly')->required(fn ($get) => $get('times') !== 'hourly'),
                TimePicker::make('from')->label('কয়টা থেকে')->seconds(false)->timezone('UTC')->default('10:00')
                    ->visible(fn ($get) => $get('times') === 'hourly')->required(fn ($get) => $get('times') === 'hourly'),
                TimePicker::make('until')->label('কয়টা পর্যন্ত')->seconds(false)->timezone('UTC')->default('20:00')->after('from')
                    ->visible(fn ($get) => $get('times') === 'hourly')->required(fn ($get) => $get('times') === 'hourly'),
                TextInput::make('every_hours')->label('প্রতি কত ঘণ্টায়')->numeric()->integer()->minValue(1)->maxValue(12)->default(2)
                    ->visible(fn ($get) => $get('times') === 'hourly')->required(fn ($get) => $get('times') === 'hourly'),
            ]),
            Toggle::make('active')->label('চালু')->default(true),
        ])->columns(1);
    }

    /** The form's text estimate into minutes; only the chosen fields stay. */
    public static function clean(array $data): array
    {
        $data['estimate_minutes'] = StaffTasks::parseMinutes($data['estimate'] ?? null);
        unset($data['estimate']);
        if (($data['days'] ?? 'daily') !== 'weekdays') {
            $data['weekdays'] = null;
        }
        if (($data['days'] ?? 'daily') !== 'every') {
            $data['every_days'] = null;
        }
        if (($data['times'] ?? 'once') === 'hourly') {
            $data['at'] = null;
        } else {
            $data['from'] = $data['until'] = $data['every_hours'] = null;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label('কাজ')->weight('semibold')->wrap()
                    ->description(fn (StaffTaskRepeat $r) => $r->user?->name ?: $r->user?->phone),
                TextColumn::make('rule')->label('কখন')->state(fn (StaffTaskRepeat $r) => $r->rule())->wrap(),
                TextColumn::make('week')->label('গত ৭ দিন')
                    ->state(function (StaffTaskRepeat $r) {
                        $w = $r->lastWeek();

                        return $w['total'] ? Order::banglaDigits($w['total']).' বারের '.Order::banglaDigits($w['done']).' বার করা হয়েছে' : '—';
                    })
                    ->color(fn (StaffTaskRepeat $r) => ($w = $r->lastWeek())['total'] && $w['done'] < $w['total'] ? 'warning' : null),
                ToggleColumn::make('active')->label('চালু'),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('user')->whereNull('plan_step_id')) // F250: a plan's steps are changed on the plan
            ->recordActions([
                EditAction::make()->mutateDataUsing(fn (array $data) => self::clean($data)),
                DeleteAction::make()->modalDescription('এরপর আর আসবে না। আগে আসা কাজগুলো যেমন আছে থাকবে।'),
            ])
            ->emptyStateHeading('এখনো কোনো নিয়মিত কাজ নেই');
    }

    public static function getPages(): array
    {
        return ['index' => ManageStaffTaskRepeats::route('/')];
    }
}
