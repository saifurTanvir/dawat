<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\Order;
use App\Services\Regular\NoAnswer;
use App\Services\Settings\Cutoffs;
use App\Support\ContactHours;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Owner, 5 Dec: the cut-off times for cooks and customers are the admin's, not fixed in code.
 * Same rules as before; the defaults are the old times. Only admins open it.
 */
class CutoffsPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.cutoffs';

    protected static ?string $slug = 'cutoffs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'সময়সীমা';

    protected static ?string $title = 'গৃহিণী আর গ্রাহকের সময়সীমা';

    protected static ?int $navigationSort = 4;

    protected function getHeaderActions(): array
    {
        return [$this->editAction(), $this->rulesAction(), $this->resetAction()];
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->label('সময় বদলান')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalDescription('বদলালে সাথে সাথে অ্যাপে, SMS-এ আর বটের কথায় নতুন সময় লাগবে।')
            ->fillForm(fn () => Cutoffs::all())
            ->schema([
                Section::make('গৃহিণী')->schema([
                    self::time('cook_tomorrow_from', 'আগের দিন এই সময় থেকে "কাল খাবার দেবেন?" বদলানো যায়।'),
                    self::time('cook_tomorrow_until', 'এই সময়ের পরে কালকের উত্তর আর বদলানো যায় না। "না" দিলে মাঝরাতের পর গ্রাহক আর এলাকা ম্যানেজার জানেন।', untilMidnight: true),
                    self::time('menu_reminder', 'যাঁরা এখনো "কাল কী রান্না করবেন" পাঠাননি, আগের দিন এই সময়ে মনে করিয়ে দেওয়া হয়।'),
                    self::time('menu_until', 'আগের দিন এর মধ্যে কালকের খাবার আর দাম দিতে হয়; না দিলে আগের দামে "আজকের ঘরের খাবার" ঠিক হয়, আর তখনই গ্রাহকদের কালকের খাবার-দাম জানানো হয়।'),
                    self::time('menu_publish', 'সেদিন সকালে এই সময়ে আগের রাতের খাবার পোস্ট হয় আর নিয়মিত গ্রাহকের বক্স বুক হয়। আশেপাশের ক্রেতারা দেখেন গৃহিণী "খাবার তৈরি" চাপলে।'),
                    self::time('ready_lunch_from'),
                    self::time('ready_lunch_to', 'এর পরে দুপুরের জন্য ফিডে পোস্টও দেওয়া যায় না।'),
                    self::time('ready_dinner_from'),
                    self::time('ready_dinner_to', 'এর পরে রাতের জন্য ফিডে পোস্টও দেওয়া যায় না।'),
                    self::number('decline_minutes', 'ফিডের ক্রেতা অর্ডার দেওয়ার পর এত মিনিট পর্যন্ত গৃহিণী নিজে বাতিল করতে পারেন।'),
                ])->columns(2),
                Section::make('গ্রাহক')->schema([
                    self::time('customer_tomorrow_until', 'কালকের খাবার-দাম দেখে "কাল খাবার নেবেন?" আর কালকের পুরো দিনের ছুটি আজ এই সময় পর্যন্ত বদলানো যায়। কিছু না বললে খাবেন।', untilMidnight: true),
                    self::number('customer_days_ahead', 'সেটিংসে সামনের কত দিনের ছুটি দেওয়া যায়।'),
                    self::number('price_ask_minutes', 'নিয়মিত গ্রাহকের দাম এখন আগের রাতেই জানানো হয়; এটা শুধু রাতে মেনু না পেয়ে সকালে পোস্ট হওয়া খাবারে খাটে।'),
                ])->columns(2),
            ])
            ->action(function (array $data) {
                $errors = Cutoffs::save($data, auth()->user());
                if ($errors !== []) {
                    Notification::make()->title('রাখা গেল না')->body(implode("\n", $errors))->danger()->persistent()->send();
                    throw ValidationException::withMessages(['menu_until' => $errors[0]]);
                }
                Notification::make()->title('সময় রাখা হয়েছে')->body('অ্যাপ, SMS আর বট এখন থেকে নতুন সময় বলবে।')->success()->send();
            });
    }

    /** F266 (owner, 1 Jan): when nobody says anything by night. */
    public function rulesAction(): Action
    {
        return Action::make('noAnswer')
            ->label('না জানালে কী হবে')
            ->icon(Heroicon::OutlinedQuestionMarkCircle)
            ->color('warning')
            ->modalDescription('সবার জন্য একটা নিয়ম। কোনো গ্রাহক বা গৃহিণীর জন্য উল্টোটা লাগলে তাঁর পাতায় "রাতে না জানালে"/"রাতে মেনু না দিলে" থেকে দিন।')
            ->fillForm(fn () => NoAnswer::rules())
            ->schema([
                Radio::make('customer')->label('গ্রাহক রাতে "নেব" না জানালে')->options(NoAnswer::CUSTOMER)->required()
                    ->helperText('"না জানালে খাবার যাবে না": রাত শেষে যাঁরা "নেব" দেননি, তাঁদের খাবার যাবে না, আর তাঁরা নোটিফিকেশন পাবেন।'),
                Radio::make('cook')->label('গৃহিণী রাতে মেনু না দিলে')->options(NoAnswer::COOK)->required()
                    ->helperText('"আগের দিনের মেনু": শেষ যে মেনু আর দাম দিয়েছিলেন, সেটাই আবার যাবে।'),
                DatePicker::make('from')->label('কোন দিনের খাবার থেকে এই নিয়ম')->native(false)->displayFormat('d M Y')->required(),
            ])
            ->action(function (array $data) {
                NoAnswer::save($data['customer'], $data['cook'], substr((string) $data['from'], 0, 10), auth()->user());
                Notification::make()->title('নিয়ম রাখা হয়েছে')->success()->send();
            });
    }

    public function resetAction(): Action
    {
        return Action::make('reset')
            ->label('আগের মতো করুন')
            ->color('gray')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->requiresConfirmation()
            ->modalDescription('সব সময় শুরুর মতো হবে: বিকেল ৩টা–রাত ১২টা, সকাল ৯টা ও ১০টা, দুপুর ১০টা–২টা, রাত ৫টা–৯টা, ১০ মিনিট, রাত ১২টা, ১৪ দিন, ৪৫ মিনিট।')
            ->action(function () {
                Cutoffs::save(Cutoffs::DEFAULTS, auth()->user());
                Notification::make()->title('শুরুর সময়ে ফেরানো হয়েছে')->success()->send();
            });
    }

    /** Every quarter hour of the day, shown as Bangla clock times. Midnight only for "until". */
    private static function time(string $key, ?string $help = null, bool $untilMidnight = false): Select
    {
        $options = [];
        for ($m = 0; $m < 24 * 60; $m += 15) {
            $hm = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            $options[$hm] = ContactHours::clock($hm);
        }
        if ($untilMidnight) {
            unset($options['00:00']);
            $options['24:00'] = 'রাত ১২টা (মাঝরাত)';
        }

        return Select::make($key)->label(Cutoffs::LABELS[$key])->options($options)->searchable()->required()->helperText($help);
    }

    private static function number(string $key, string $help): TextInput
    {
        return TextInput::make($key)->label(Cutoffs::LABELS[$key])->numeric()->integer()->required()->helperText($help);
    }

    protected function getViewData(): array
    {
        $all = Cutoffs::all();

        return [
            'rows' => collect(Cutoffs::LABELS)->map(fn (string $label, string $key) => [
                'label' => $label,
                'value' => in_array($key, Cutoffs::TIME_KEYS, true) ? ContactHours::clock((string) $all[$key]) : Order::banglaDigits((string) $all[$key]).($key === 'customer_days_ahead' ? ' দিন' : ' মিনিট'),
                'changed' => (string) $all[$key] !== (string) ($key === 'price_ask_minutes' ? config('dawat.orders.ask_minutes', 45) : Cutoffs::DEFAULTS[$key]),
                'token' => '{{'.$key.'}}',
            ])->values(),
        ];
    }
}
