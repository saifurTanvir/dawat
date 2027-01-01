<?php

namespace App\Filament\Resources\Customers;

use App\Actions\EnsurePerson;
use App\Actions\PairCustomer;
use App\Enums\CustomerStatus;
use App\Enums\MealSlot;
use App\Filament\Actions\CloneActions;
use App\Filament\Actions\LoginHelpActions;
use App\Filament\Actions\RemarkActions;
use App\Filament\Actions\RemovalActions;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Concerns\SearchesByEnglishLetters;
use App\Filament\RelationManagers\CustomerOrdersRelationManager;
use App\Filament\RelationManagers\CustomerReviewsRelationManager;
use App\Filament\Resources\Bills\BillResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Support\DeclineFields;
use App\Filament\Support\FeatureGate;
use App\Filament\Support\LocationField;
use App\Filament\Support\PhoneField;
use App\Filament\Tables\PhoneColumn;
use App\Jobs\SendCustomerWelcome;
use App\Models\Area;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\Loyalty\Loyalty;
use App\Services\Money\PayModes;
use App\Services\Orders\Billing;
use App\Services\Orders\BookingPlanner;
use App\Services\Otp\LoginHelp;
use App\Services\Regular\Declines;
use App\Services\Regular\NoAnswer;
use App\Services\Regular\PairingSuggester;
use App\Support\BnDate;
use App\Support\ContactHours;
use App\Support\FreshStart;
use App\Support\Geo\Geocoder;
use App\Support\Geo\MapLink;
use App\Support\PhoneNumber;
use App\Support\Roles;
use App\Support\WhatsApp;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

/** F25: regular customers, their standing booking and who feeds and delivers to them. */
class CustomerResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;
    use SearchesByEnglishLetters;

    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $modelLabel = 'নিয়মিত গ্রাহক';

    protected static ?string $pluralModelLabel = 'নিয়মিত গ্রাহক';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $waiting = Customer::where('status', CustomerStatus::Waiting)->count();

        return $waiting ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return Order::banglaDigits((string) Customer::where('status', CustomerStatus::Waiting)->count()).' জন নিয়মিত গ্রাহক এখনো কোনো গৃহিণীর সাথে জুটি পাননি — তাঁরা এখনো খাবার পাচ্ছেন না';
    }

    /** Fields shared by create and edit. */
    public static function bookingFields(): array
    {
        return [
            // F111: only where delivery runs now (admin → এলাকা → "গ্রাহকের তালিকায়")
            Select::make('area_id')->label('এলাকা')
                ->options(fn ($record) => Area::customerOptions($record instanceof Customer ? $record->area_id : null))
                ->searchable()->required(),
            // F68: an office employee — their box goes in the office's drop.
            Select::make('company_id')->label('অফিস (কর্মী হলে)')
                ->options(fn () => Company::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                ->searchable()->placeholder('অফিস নয়')
                ->helperText('অফিস বাছলে এই গ্রাহকের বক্স অফিসের বাকিদের সাথে একসাথে যাবে, অফিসের দায়িত্বপ্রাপ্ত লোক বুঝে নেবেন।'),
            Textarea::make('address')->label('ডেলিভারির ঠিকানা')->required()->maxLength(255)->rows(2)
                ->helperText('বাসা, রোড, ফ্ল্যাট, চেনার মতো কিছু। শুধু অ্যাডমিন আর এই গ্রাহকের এলাকা ম্যানেজার দেখবেন।'),
            CheckboxList::make('meal_slots')->label('কোন বেলা')->options(MealSlot::options())->required()->columns(4),
            TextInput::make('plates')->label('প্রতি বেলায় কয় প্লেট')->numeric()->minValue(1)->maxValue(10)->default(1)->required(),
            TextInput::make('max_price_taka')->label('প্রতি প্লেট সর্বোচ্চ দাম (৳)')->numeric()->minValue(20)->maxValue(2000)
                ->helperText('এর বেশি দাম হলে নিজে থেকে বুক না হয়ে গ্রাহককে জিজ্ঞেস করা হবে। খালি = সীমা নেই।')
                ->afterStateHydrated(fn ($component, $record) => $component->state($record instanceof Customer && $record->max_price_paisa ? intdiv($record->max_price_paisa, 100) : $component->getState())),
            // F262 (owner, 31 Dec): a flat price per plate by default; or worked out as before
            Select::make('price_mode')->label('দামের নিয়ম')->options(PayModes::CUSTOMER_MODES)->default('flat')->selectablePlaceholder(false)->native(false)->live()
                ->helperText('নির্দিষ্ট দাম: প্রতি প্লেট ঠিক এই টাকা, ডেলিভারি-বক্স সব এর মধ্যে। হিসাব করা দাম: গৃহিণীর খাবারের দাম + ডেলিভারি + বক্স। বদলালে আজ থেকে যেসব বক্সের টাকা এখনো নেওয়া বা বিল হয়নি সেগুলোতে লাগে।'),
            TextInput::make('flat_price_taka')->label('প্রতি প্লেট দাম (৳)')->numeric()->minValue(1)->maxValue(2000)->default(200)
                ->visible(fn ($get) => $get('price_mode') !== 'dynamic')
                ->afterStateHydrated(fn ($component, $record) => $component->state($record instanceof Customer ? intdiv((int) ($record->flat_price_paisa ?: PayModes::DEFAULT_FLAT_PAISA), 100) : ($component->getState() ?? 200))),
            // F266 (owner, 1 Jan): what happens when they say nothing by night
            Select::make('no_answer')->label('রাতে না জানালে')
                ->options(fn () => ['' => 'সবার নিয়ম ('.NoAnswer::CUSTOMER[NoAnswer::rules()['customer']].')'] + NoAnswer::CUSTOMER)
                ->default('')->selectablePlaceholder(false)->native(false)
                ->formatStateUsing(fn ($state) => $state ?? '')
                ->helperText('"সময়সীমা" পাতায় সবার নিয়ম। এখানে শুধু এই গ্রাহকের জন্য উল্টোটা দিতে পারেন।'),
            CheckboxList::make('weekdays')->label('কোন দিন')
                ->options(array_combine(Customer::ALL_WEEKDAYS, Customer::WEEKDAY_LABELS))
                // F174 (owner, 8 Dec): a customer may have no day for now — then no box comes until days are picked.
                ->default(Customer::ALL_WEEKDAYS)->columns(7)
                ->helperText('কোনো দিন না বাছলে এই গ্রাহকের কাছে খাবার যাবে না, যতদিন না দিন বাছা হয়। গ্রাহকের অ্যাপে দিন বাছতে বলা হবে।'),
            Textarea::make('note')->label('খাবার নিয়ে কিছু (ঝাল কম, ডায়াবেটিস…)')->maxLength(300)->rows(2),
            Select::make('billing')->label('টাকা কীভাবে দেবেন')->options(Customer::BILLING_LABELS)->default('each')->required()->native(false)->live()
                ->helperText('সাপ্তাহিক/মাসিক: গ্রাহকের বিলের দিনে সকালে আগের দিন পর্যন্ত বিল হয়; এলাকা ম্যানেজার শুধু সেদিন বিলের টাকা নিতে পারেন। দিন পার হলে কাস্টমার এক্সপেরিয়েন্সের তালিকায় যায়।'),
            // F219: their own bill day
            Select::make('pay_weekday')->label('কোন বারে বিল')->options(Kitchen::WEEKDAYS)->default(6)->native(false)
                ->visible(fn ($get) => $get('billing') === 'weekly'),
            Select::make('pay_monthday')->label('মাসের কোন তারিখে বিল')->options(array_combine(range(1, 28), array_map(fn ($d) => Order::banglaDigits($d), range(1, 28))))->default(1)->native(false)
                ->visible(fn ($get) => $get('billing') === 'monthly'),
            // F182
            Toggle::make('is_receiver')->label('অফিসের ট্রিপ বুঝে নেন (রিসিভার)')
                ->helperText('অফিস "দলের একজন নেবেন" হলে প্রতি ট্রিপে এমন কেউ থাকলে তিনিই রিসিভার হন।'),
        ];
    }

    public static function createFields(): array
    {
        return [
            PhoneField::make()->helperText('এই নম্বরে OTP দিয়ে গ্রাহক নিজেও অ্যাপে দেখতে পারবেন।'),
            TextInput::make('name')->label('নাম')->required()->maxLength(60),
            ...self::bookingFields(),
            // F62: the home pin, to find the nearest free cook
            LocationField::make('where'),
            Toggle::make('welcome_sms')->label('স্বাগতম SMS পাঠান')->default(true)->visible(fn () => (bool) config('dawat.sms_extra')) // owner, 1 Jan: SMS off
                ->helperText('দাওয়াত কী, খাবারের খবর কোথায় পাবেন আর অ্যাপে কীভাবে ঢুকবেন — একটা ছোট SMS।'),
        ];
    }

    public static function createCustomer(array $data, string $source = 'admin'): Customer
    {
        return DB::transaction(function () use ($data, $source) {
            $user = app(EnsurePerson::class)($data['phone'], $data['name'], Roles::BUYER);
            $customer = $user->customer ?? new Customer(['user_id' => $user->id, 'source' => $source]);
            $isNew = ! $customer->exists;
            // Asking again after stopping, or re-entered by an admin: update in place.
            $customer->fill(self::bookingData($data));
            // F62: a home pin given in the form
            if ($point = app(Geocoder::class)->point($data['where'] ?? null)) {
                $customer->location = $point;
            }
            $customer->save();

            if ($isNew && ($data['welcome_sms'] ?? false)) {
                SendCustomerWelcome::dispatch($customer->id)->afterCommit();
            }

            return $customer;
        });
    }

    public static function bookingData(array $data): array
    {
        return [
            'area_id' => $data['area_id'],
            'company_id' => filled($data['company_id'] ?? null) ? (int) $data['company_id'] : null,
            'address' => trim($data['address']),
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            'meal_slots' => array_values($data['meal_slots']),
            'plates' => (int) $data['plates'],
            'max_price_paisa' => filled($data['max_price_taka'] ?? null) ? (int) $data['max_price_taka'] * 100 : null,
            'weekdays' => array_map('intval', array_values($data['weekdays'] ?? [])),
            'billing' => array_key_exists($data['billing'] ?? '', Customer::BILLING_LABELS) ? $data['billing'] : 'each',
            'pay_weekday' => ($data['billing'] ?? '') === 'weekly' && isset($data['pay_weekday']) ? (int) $data['pay_weekday'] : null, // F219
            'pay_monthday' => ($data['billing'] ?? '') === 'monthly' && isset($data['pay_monthday']) ? max(1, min(28, (int) $data['pay_monthday'])) : null,
            'is_receiver' => (bool) ($data['is_receiver'] ?? false),
        ] + (array_key_exists('no_answer', $data) ? ['no_answer' => array_key_exists((string) $data['no_answer'], NoAnswer::CUSTOMER) ? $data['no_answer'] : null] : [])
          + (isset($data['price_mode']) ? [ // F262: only from the admin form
              'price_mode' => $data['price_mode'] === 'dynamic' ? 'dynamic' : 'flat',
              'flat_price_paisa' => isset($data['flat_price_taka']) ? max(1, (int) $data['flat_price_taka']) * 100 : PayModes::DEFAULT_FLAT_PAISA,
          ] : []);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::bookingFields());
    }

    /** F55/F129: only cooks with plates left for this customer, nearest first; the suggested one is marked. */
    public static function kitchenOptions(Customer $customer): array
    {
        $currentId = $customer->pairing?->kitchen_id;
        $rows = app(PairingSuggester::class)->freeCooks($customer);
        $suggestedId = $rows->first()['kitchen']->id ?? null;

        return $rows->mapWithKeys(fn (array $row) => [$row['kitchen']->id => sprintf(
            '%s — %s — %s%s%s',
            $row['kitchen']->display_name,
            $row['kitchen']->area?->name ?? 'এলাকা নেই',
            PairingSuggester::distanceText($row['distance_m']),
            $row['kitchen']->id === $suggestedId ? ' ★ সাজেশন' : '',
            $row['kitchen']->id === $currentId ? ' (এখনকার)' : '',
        )])->all();
    }

    /** F55: shahidars of the customer's area, fewest regular customers first. */
    public static function shahidarOptions(Customer $customer): array
    {
        return app(PairingSuggester::class)->shahidars($customer)
            ->values()
            ->mapWithKeys(fn (User $u, int $i) => [$u->id => sprintf(
                '%s (%s) — %s জন নিয়মিত গ্রাহক%s',
                $u->name,
                $u->phone,
                Order::banglaDigits($u->load),
                $i === 0 ? ' ★ সাজেশন' : '',
            )])
            ->all();
    }

    /** What the platform suggests for this customer right now. */
    private static function suggestion(Customer $customer): array
    {
        $suggester = app(PairingSuggester::class);
        $cook = $suggester->suggestCook($customer);

        return [
            'kitchen_id' => $cook['kitchen']->id ?? null,
            'kitchen_name' => $cook['kitchen']->display_name ?? null,
            'distance_m' => $cook['distance_m'] ?? null,
            'shahidar_id' => $suggester->suggestShahidar($customer)?->id,
        ];
    }

    /** F55: set the customer's home pin from a pasted map link or "lat, lng". */
    public static function pinAction(): Action
    {
        return Action::make('pin')
            ->label('বাসার পিন')
            ->icon(Heroicon::OutlinedMapPin)
            ->color('gray')
            ->modalDescription('গ্রাহকের পাঠানো লোকেশন লিংক পেস্ট করুন, তাঁর বাসায় থাকলে "এখানকার লোকেশন" চাপুন, বা ঠিকানা খুঁজুন। শুধু অ্যাডমিনরা দেখবেন; কাছের খালি গৃহিণী খুঁজতে লাগে।')
            ->fillForm(fn (Customer $record) => ['where' => $record->location ? sprintf('%.6f, %.6f', $record->location->lat, $record->location->lng) : null])
            ->schema([LocationField::make('where', 'বাসার লোকেশন', required: true)])
            ->action(function (Customer $record, array $data) {
                $record->location = app(Geocoder::class)->point($data['where']);
                $record->save();
                Notification::make()->title('বাসার পিন রাখা হয়েছে')->success()->send();
            });
    }

    public static function pairAction(): Action
    {
        return Action::make('pair')
            ->label(fn (Customer $record) => $record->pairing ? 'জুটি বদলান' : 'জুটি বাঁধুন')
            ->icon(Heroicon::OutlinedLink)
            ->color('success')
            // F55: a new pairing starts on the platform's suggestion.
            ->fillForm(function (Customer $record) {
                $suggested = self::suggestion($record);

                return [
                    'kitchen_id' => $record->pairing?->kitchen_id ?? $suggested['kitchen_id'],
                    'shahidar_id' => $record->pairing?->shahidar_id ?? $suggested['shahidar_id'],
                ];
            })
            ->schema(fn (Customer $record) => [
                Callout::make('প্ল্যাটফর্মের সাজেশন')
                    ->description(fn () => Str::after(app(PairingSuggester::class)->suggestionLine($record), 'প্ল্যাটফর্মের সাজেশন: '))
                    ->status(fn () => self::suggestion($record)['kitchen_id'] ? 'info' : 'warning'),
                Select::make('kitchen_id')->label('গৃহিণী (রান্নাঘর)')->options(self::kitchenOptions($record))->required()->searchable()->live()
                    ->helperText('শুধু অনুমোদিত গৃহিণী, যাঁর এই গ্রাহকের বেলায় প্লেট খালি আছে ("দিনে কত প্লেট", না জানালে ১)। কাছের জন আগে।'),
                // The suggested or chosen cook: call or WhatsApp her from here before pairing.
                Placeholder::make('cook_contact')->label('গৃহিণীর সাথে কথা')->hiddenLabel()
                    ->visible(fn (Get $get) => filled($get('kitchen_id')))
                    ->content(fn (Get $get) => self::cookContact(Kitchen::with('user')->find($get('kitchen_id')))),
                Callout::make('আপনি সাজেশনের বাইরে বেছেছেন')
                    ->description(fn () => 'সাজেশন ছিল '.self::suggestion($record)['kitchen_name'].'। অন্যজনকে বেছে নেওয়া যায় — ঠিক থাকলে সেভ করুন, জুটির ইতিহাসে লেখা থাকবে।')
                    ->warning()
                    ->visible(fn (Get $get) => ($s = self::suggestion($record)['kitchen_id']) && $get('kitchen_id') && (int) $get('kitchen_id') !== $s),
                Select::make('shahidar_id')->label('এলাকা ম্যানেজার')->options(self::shahidarOptions($record))->required()
                    ->helperText('এই এলাকার ম্যানেজার, যার হাতে কম গ্রাহক তিনি আগে। একজন এলাকা ম্যানেজার অনেকজনকে দিতে পারেন।'),
                Textarea::make('reason')->label('বদলানোর কারণ')->maxLength(300)->rows(2)
                    ->visible(fn () => $record->pairing !== null)->required(fn () => $record->pairing !== null),
                // F59: where they came from
                TextEntry::make('user.campaign')->label('ক্যাম্পেইন')->placeholder('—')
                    ->visible(fn ($record) => filled($record->user?->campaign)),
                TextEntry::make('user.intake_note')->label('তালিকার নোট')->placeholder('—')
                    ->visible(fn ($record) => filled($record->user?->intake_note)),
                // F57
                ...LoginHelpActions::callCheckbox($record->user),
            ])
            ->action(function (Customer $record, array $data) {
                LoginHelpActions::confirmCall($record->user, $data);
                $suggested = self::suggestion($record);
                $pairing = app(PairCustomer::class)(
                    $record,
                    Kitchen::findOrFail($data['kitchen_id']),
                    User::findOrFail($data['shahidar_id']),
                    auth()->user(),
                    $data['reason'] ?? null,
                    $suggested,
                );
                Notification::make()->title('জুটি বাঁধা হয়েছে')
                    ->body($pairing->followedSuggestion() === false ? "সাজেশন ছিল {$suggested['kitchen_name']}, আপনি বেছেছেন {$pairing->kitchen->display_name}।" : null)
                    ->success()->send();
            });
    }

    /** Call / WhatsApp buttons for a cook in the pairing form. No customer name goes to her. */
    public static function cookContact(?Kitchen $kitchen): ?HtmlString
    {
        if (! $kitchen?->user) {
            return null;
        }
        $btn = 'display:inline-flex;align-items:center;gap:.35rem;font-weight:600;padding:.45rem .9rem;border-radius:.5rem;text-decoration:none;color:#fff';
        $wa = ContactHours::whatsappUrl($kitchen->user->phone, 'আসসালামু আলাইকুম, দাওয়াত থেকে বলছি। আপনার কাছাকাছি একজন নিয়মিত গ্রাহকের খাবারের ব্যাপারে কথা বলতে চাই।');
        $numbers = collect([$kitchen->user->phone, $kitchen->contact_phone])->filter()->unique()->values();
        $calls = $numbers->map(fn (string $n, int $i) => '<a href="tel:+'.e(PhoneNumber::international($n)).'" style="'.$btn.';background:#15803d">📞 '.($i ? 'অন্য নম্বরে কল' : 'ফোন করুন').'</a>')->implode(' ');

        return new HtmlString(
            '<div style="border:1px solid rgba(127,127,127,.35);border-radius:.75rem;padding:.75rem 1rem">'
            .'<div style="font-weight:600">'.e($kitchen->display_name).' · <span style="font-variant-numeric:tabular-nums">'.e($numbers->implode(', ')).'</span></div>'
            .'<div style="font-size:.85rem;opacity:.8;margin:.2rem 0 .6rem">'.e(ContactHours::adminLine($kitchen->user)).'</div>'
            .'<div style="display:flex;flex-wrap:wrap;gap:.5rem">'.$calls
            .($wa ? ' <a href="'.e($wa).'" target="_blank" rel="noopener" style="'.$btn.';background:#16a34a">💬 WhatsApp</a>' : '')
            .'</div></div>'
        );
    }

    /** The person's nearest open follow-up day, for sorting. */
    public static function nextFollowUpQuery(): \Illuminate\Database\Query\Builder
    {
        return Remark::query()->selectRaw('min(follow_up_on)')->whereColumn('remarks.user_id', 'customers.user_id')
            ->whereNotNull('follow_up_on')->whereNull('done_at')->toBase();
    }

    /** Owner (21 Dec): "খাবার নেবেন না" — why, and when to reach them again (was "নিয়মিত খাবার বন্ধ"). */
    public static function stopAction(): Action
    {
        return Action::make('stop')
            ->label('খাবার নেবেন না')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (Customer $record) => $record->status !== CustomerStatus::Stopped)
            ->modalHeading(fn (Customer $record) => ($record->user?->name ?: 'গ্রাহক').' — খাবার নেবেন না')
            ->modalDescription('জুটি থাকলে খুলে যাবে। ইনি "খাবার নেবেন না" তালিকায় যাবেন; আবার যোগাযোগের দিন এলে "আজকের ফলো-আপ"-এ নাম আসবে।')
            ->schema(DeclineFields::make())
            ->action(function (Customer $record, array $data) {
                app(Declines::class)->decline($record, $data['decline_reason'], $data['decline_note'] ?? null, DeclineFields::followUpOn($data), auth()->user());
                Notification::make()->title('"খাবার নেবেন না" তালিকায় রাখা হলো')->success()->send();
            });
    }

    public static function pauseAction(): Action
    {
        return Action::make('pause')
            ->label('বিরতি দিন')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->visible(fn (Customer $record) => $record->isActive())
            ->schema([
                DatePicker::make('starts_on')->label('কবে থেকে')->required()->native(false)->default(BookingPlanner::today()),
                DatePicker::make('ends_on')->label('কবে পর্যন্ত')->required()->native(false)->afterOrEqual('starts_on'),
                TextInput::make('reason')->label('কারণ')->maxLength(200),
            ])
            ->action(function (Customer $record, array $data) {
                app(BookingPlanner::class)->pause(
                    $record,
                    Carbon::parse($data['starts_on'])->toDateString(),
                    Carbon::parse($data['ends_on'])->toDateString(),
                    auth()->id(),
                    $data['reason'] ?? null,
                );
                Notification::make()->title('বিরতি দেওয়া হয়েছে')->success()->send();
            });
    }

    /** F45: the cook posted before the pairing (or booking change): book from that post now. */
    public static function bookNowAction(): Action
    {
        return Action::make('bookNow')
            ->label('আজকের পোস্ট থেকে বুক করুন')
            ->icon(Heroicon::OutlinedBolt)
            ->color('success')
            ->visible(fn (Customer $record) => collect(app(BookingPlanner::class)->todayReasons($record))->contains('can_book', true))
            ->requiresConfirmation()
            ->modalDescription('গৃহিণীর আজকের চালু পোস্ট থেকে এই গ্রাহকের বক্স বুক হবে। গ্রাহক আর এলাকা ম্যানেজার নোটিফিকেশন পাবেন।')
            ->action(function (Customer $record) {
                $n = app(BookingPlanner::class)->bookLate($record)->count();
                Notification::make()->title($n ? Order::banglaDigits((string) $n).'টা বক্স বুক হয়েছে' : 'বুক করার মতো প্লেট পাওয়া যায়নি')
                    ->{$n ? 'success' : 'warning'}()->send();
            });
    }

    /** F39: bill the boxes received so far (or up to a date). */
    public static function issueBillAction(): Action
    {
        return Action::make('issueBill')
            ->label('বিল তৈরি করুন')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('warning')
            ->visible(fn (Customer $record) => app(Billing::class)->unbilled($record)->exists())
            ->modalDescription(fn (Customer $record) => 'বিল হয়নি এমন '.Order::banglaDigits((string) app(Billing::class)->unbilled($record)->count())
                .'টা বক্স, মোট ৳'.Order::banglaDigits((string) intdiv(app(Billing::class)->unbilledTotal($record), 100)).'। গ্রাহক অ্যাপে নোটিফিকেশন পাবেন।')
            ->schema([
                DatePicker::make('to')->label('কোন তারিখ পর্যন্ত')->native(false)->default(BookingPlanner::today())->required(),
            ])
            ->action(function (Customer $record, array $data, $livewire) {
                $bill = app(Billing::class)->issue($record, auth()->user(), Carbon::parse($data['to'])->toDateString());
                Notification::make()->title('বিল '.$bill->number.' তৈরি হয়েছে')->success()->send();
                $livewire->redirect(BillResource::getUrl('view', ['record' => $bill]));
            });
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('সারাংশ')->columnSpanFull()->schema([ViewEntry::make('history_summary')->label('সারাংশ')->hiddenLabel()->view('filament.history.summary-customer')]),
            Section::make('গ্রাহক')->columns(3)->schema([
                TextEntry::make('price_rule')->label('দামের নিয়ম')->state(fn (Customer $record) => ($f = PayModes::flatFor($record)) !== null ? 'নির্দিষ্ট: প্রতি প্লেট ৳'.Order::banglaDigits((string) intdiv($f, 100)) : 'হিসাব করা দাম'), // F262
                TextEntry::make('user.name')->label('নাম'),
                TextEntry::make('user.phone')->label('ফোন')->copyable(),
                // F57
                TextEntry::make('number_check')->label('নম্বর যাচাই')
                    ->state(fn ($record) => LoginHelp::label($record->user))
                    ->badge()->color(fn ($record) => $record->user?->phone_verified_at ? 'success' : 'warning'),
                TextEntry::make('status')->label('অবস্থা')->badge(),
                TextEntry::make('call_now')->label('কল করা যাবে?')->columnSpan(2)
                    ->state(fn (Customer $record) => ContactHours::adminLine($record->user, $record->todayOrders()->pluck('meal_slot')->all()))
                    ->url(fn (Customer $record) => ContactHours::whatsappUrl($record->user->phone), shouldOpenInNewTab: WhatsApp::newTab())
                    ->helperText('ক্লিক করলে হোয়াটসঅ্যাপ খুলবে — ফ্রি মেসেজ বা কল।'),
                TextEntry::make('area.name')->label('এলাকা'),
                TextEntry::make('address')->label('ঠিকানা')->columnSpan(2),
                // F55: admins only; used to find the nearest free cook.
                TextEntry::make('home_pin')->label('বাসার পিন')
                    ->state(fn (Customer $record) => $record->location ? 'দেওয়া আছে — ম্যাপে দেখুন' : 'নেই (দূরত্ব এলাকার মাঝখান থেকে আন্দাজ)')
                    ->url(fn (Customer $record) => $record->location ? MapLink::googleMaps($record->location) : null, shouldOpenInNewTab: true)
                    ->color(fn (Customer $record) => $record->location ? 'primary' : 'gray'),
                TextEntry::make('booking')->label('বুকিং')->state(fn (Customer $record) => $record->bookingSummary())->columnSpan(2),
                TextEntry::make('note')->label('খাবার নিয়ে')->placeholder('—'),
                TextEntry::make('billing')->label('টাকা দেন')->formatStateUsing(fn (?string $state, Customer $record) => (Customer::BILLING_LABELS[$state] ?? '—').($record->paysByBill() ? ' · '.$record->payDayLabel() : '')), // F219
                TextEntry::make('unbilled')->label('বিল হয়নি এমন')
                    ->state(fn (Customer $record) => '৳'.Order::banglaDigits((string) intdiv(app(Billing::class)->unbilledTotal($record), 100))),
                TextEntry::make('billed_due')->label('বিলের বাকি')
                    ->state(fn (Customer $record) => '৳'.Order::banglaDigits((string) intdiv((int) $record->bills()->whereIn('status', ['open', 'partial'])->get()->sum(fn (Bill $b) => $b->duePaisa()), 100))),
            ]),
            // Owner (30 Dec): loyalty — 10 points a meal, every 5th meal ৳10/20/30/40 off.
            Section::make('লয়্যালটি')->columns(4)->schema([
                TextEntry::make('loyalty_points')->label('পয়েন্ট')
                    ->state(fn (Customer $record) => Order::banglaDigits((string) Loyalty::summary($record->user_id)['points'])),
                TextEntry::make('loyalty_meals')->label('পৌঁছানো খাবার')
                    ->state(fn (Customer $record) => Order::banglaDigits((string) Loyalty::summary($record->user_id)['meals']).' (গণনা '.BnDate::day(Loyalty::start()).' থেকে)'),
                TextEntry::make('loyalty_next')->label('পরের ছাড়')
                    ->state(function (Customer $record) {
                        $s = Loyalty::summary($record->user_id);

                        return Order::banglaDigits((string) $s['next_no']).' নম্বর খাবারে ৳'.Order::banglaDigits((string) intdiv($s['next_paisa'], 100))
                            .' (আর '.Order::banglaDigits((string) $s['next_in']).'টা)';
                    }),
                TextEntry::make('loyalty_saved')->label('এ পর্যন্ত ছাড়')
                    ->state(fn (Customer $record) => '৳'.Order::banglaDigits((string) intdiv(Loyalty::summary($record->user_id)['saved_paisa'], 100))),
            ]),
            Section::make('আজ')
                ->description('বুকিংয়ের প্রতিটা বেলায় আজ কী হলো, বক্স না থাকলে কেন।')
                ->schema([
                    TextEntry::make('today_reasons')->label('আজ কী হবে')->hiddenLabel()->listWithLineBreaks()
                        ->state(fn (Customer $record) => collect(app(BookingPlanner::class)->todayReasons($record))
                            ->map(fn ($r) => ($r['ok'] ? '✅ ' : '⚠️ ').$r['label'].': '.$r['line'])->all() ?: ['বুকিংয়ে কোনো বেলা নেই']),
                ]),
            Section::make('বিল')->schema([
                RepeatableEntry::make('bills')->label('বিল')->hiddenLabel()->columns(5)->schema([
                    TextEntry::make('number')->label('বিল নং')
                        ->url(fn (Bill $record) => BillResource::getUrl('view', ['record' => $record])),
                    TextEntry::make('period')->label('সময়')->state(fn (Bill $record) => $record->period_from->format('j M').' – '.$record->period_to->format('j M')),
                    TextEntry::make('total_paisa')->label('মোট')->formatStateUsing(fn (int $state) => '৳'.number_format(intdiv($state, 100))),
                    TextEntry::make('due')->label('বাকি')->state(fn (Bill $record) => '৳'.number_format(intdiv($record->duePaisa(), 100))),
                    TextEntry::make('status')->label('অবস্থা')->badge()->formatStateUsing(fn (string $state) => Bill::STATUS_LABELS[$state] ?? $state)
                        ->color(fn (string $state) => BillResource::statusColor($state)),
                ])->placeholder('এখনো কোনো বিল নেই'),
            ])->collapsible(),
            Section::make('বিরতি')->schema([
                RepeatableEntry::make('upcomingPauses')->label('সামনের বিরতি')->hiddenLabel()->columns(3)->schema([
                    TextEntry::make('starts_on')->label('থেকে')->date('j M Y'),
                    TextEntry::make('ends_on')->label('পর্যন্ত')->date('j M Y'),
                    TextEntry::make('reason')->label('কারণ')->placeholder('—'),
                ])->placeholder('কোনো বিরতি নেই'),
            ])->collapsible(),
            Section::make('জুটির ইতিহাস')->schema([
                RepeatableEntry::make('pairings')->label('জুটির ইতিহাস')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('kitchen.display_name')->label('রান্নাঘর'),
                    TextEntry::make('shahidar.name')->label('এলাকা ম্যানেজার'),
                    TextEntry::make('started_at')->label('শুরু')->dateTime('j M Y'),
                    TextEntry::make('ended_at')->label('শেষ')->dateTime('j M Y')->placeholder('চলছে'),
                    TextEntry::make('end_reason')->label('বদলের কারণ')->placeholder('—')->columnSpanFull(),
                ])->placeholder('এখনো জুটি বাঁধা হয়নি'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'area', 'company', 'pairing.kitchen', 'pairing.shahidar']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('নাম')->searchable()->weight('semibold'),
                PhoneColumn::make('user.phone'),
                TextColumn::make('area.name')->label('এলাকা')->description(fn (Customer $record) => $record->company?->name),
                TextColumn::make('status')->label('অবস্থা')->badge(),
                TextColumn::make('pairing.kitchen.display_name')->label('গৃহিণী')->placeholder('—'),
                TextColumn::make('pairing.shahidar.name')->label('এলাকা ম্যানেজার')->placeholder('—'),
                TextColumn::make('booking')->label('বুকিং')->state(fn (Customer $record) => $record->bookingSummary())->wrap(),
                TextColumn::make('billing')->label('টাকা')->badge()->color('gray')->formatStateUsing(fn (?string $state) => Customer::BILLING_LABELS[$state] ?? '—'),
                TextColumn::make('created_at')->label('যোগ')->since()->sortable(),
                // Owner (21 Dec): why they said no, and when to reach them again.
                TextColumn::make('decline_reason')->label('কেন মানা')->placeholder('—')->wrap()
                    ->formatStateUsing(fn (?string $state, Customer $record) => Declines::label($state).($record->decline_note ? ' — '.$record->decline_note : ''))
                    ->description(fn (Customer $record) => $record->declined_at ? $record->declined_at->timezone('Asia/Dhaka')->format('j M Y').' বলেছেন' : null)
                    ->visible(fn ($livewire) => in_array($livewire->activeTab ?? null, ['declined', 'followup', 'all'], true)),
                TextColumn::make('next_follow_up')->label('আবার যোগাযোগ')->placeholder('—')
                    ->state(fn (Customer $record) => $record->user?->remarks()->open()->min('follow_up_on'))
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state)->format('j M Y') : null)
                    ->color(fn ($state) => $state && $state <= BookingPlanner::today() ? 'danger' : null)
                    ->visible(fn ($livewire) => in_array($livewire->activeTab ?? null, ['declined', 'followup', 'waiting', 'all'], true)),
                // F63
                RemarkActions::column('user.latestRemark'),
            ])
            ->filters([
                // Owner (30 Dec): opens on the customers who came from today, and those with a cook now; clear it for the rest.
                FreshStart::filter('created_at', fn (Builder $q) => $q->whereHas('pairings', fn (Builder $p) => $p->whereNull('ended_at')),
                    'নতুন ('.FreshStart::label().') বা জুটিতে'),
                SelectFilter::make('status')->label('অবস্থা')->options(CustomerStatus::class),
                // F130: what the zones page counts as its customers.
                Filter::make('current')->label('"খাবার নেবেন না" বাদে')
                    ->query(fn ($query) => $query->where('status', '!=', CustomerStatus::Stopped)),
                SelectFilter::make('area_id')->label('এলাকা')->relationship('area', 'name'),
                SelectFilter::make('company_id')->label('অফিস')->relationship('company', 'name'),
                SelectFilter::make('billing')->label('টাকা দেন')->options(Customer::BILLING_LABELS),
                // Owner (21 Dec)
                SelectFilter::make('decline_reason')->label('কেন মানা')->options(Declines::REASONS),
                SelectFilter::make('follow_up')->label('ফলো-আপের দিন')
                    ->options(['due' => 'আজ বা আগে', 'week' => 'এই ৭ দিনে', 'month' => 'এই মাসে', 'later' => 'পরে'])
                    ->query(function (Builder $query, array $data) {
                        $today = BookingPlanner::today();
                        $range = match ($data['value'] ?? null) {
                            'due' => [null, $today],
                            'week' => [$today, Carbon::parse($today)->addDays(7)->toDateString()],
                            'month' => [$today, Carbon::parse($today)->endOfMonth()->toDateString()],
                            'later' => [Carbon::parse($today)->addMonth()->toDateString(), null],
                            default => false,
                        };
                        if ($range === false) {
                            return $query;
                        }

                        return $query->whereHas('user.remarks', fn (Builder $r) => $r->open()
                            ->when($range[0], fn ($r) => $r->whereDate('follow_up_on', '>=', $range[0]))
                            ->when($range[1], fn ($r) => $r->whereDate('follow_up_on', '<=', $range[1])));
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                self::pairAction(),
                RemarkActions::add(fn (Customer $c) => $c->user),
                ActionGroup::make([
                    EditAction::make()->mutateDataUsing(fn (array $data) => self::bookingData($data))
                        ->after(fn (Customer $record) => app(BookingPlanner::class)->bookLate($record)),
                    CloneActions::customer(), // F155
                    RemovalActions::unpair(),
                    RemovalActions::restart(),
                    RemovalActions::deleteCustomer(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [CustomerOrdersRelationManager::class, CustomerReviewsRelationManager::class];
    }

    /** F49: find a regular customer by name or phone. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['user.name', 'user.phone', 'address'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return ($record->user?->name ?: 'গ্রাহক').' · '.$record->user?->phone;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
        ];
    }
}
