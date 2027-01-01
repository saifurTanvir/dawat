<?php

namespace App\Filament\Resources\Kitchens\Schemas;

use App\Filament\Support\EnglishSearch;
use App\Filament\Support\FeeFields;
use App\Filament\Support\LocationField;
use App\Filament\Support\ReachFields;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Money\FixedPlatePrice;
use App\Services\Regular\NoAnswer;
use App\Support\PhoneNumber;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** Admins fix details on a cook's behalf; status changes go through the moderation actions. */
class KitchenForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('রান্নাঘর')
                    ->schema([
                        TextInput::make('display_name')->label('নাম')->required()->maxLength(60),
                        Select::make('area_id')->label('এলাকা')->relationship('area', 'name')->getSearchResultsUsing(EnglishSearch::selectResults(...)),
                        Select::make('daily_plates')->label('দিনে কত প্লেট দেবেন (F77)')->options(Kitchen::dailyPlateOptions())->placeholder('এখনো জানাননি'),
                        // F125: by default one meal from her per meal of the day; more only when the admin says so
                        Select::make('max_posts_per_slot')->label('এক বেলায় সর্বোচ্চ কয়টা খাবার')
                            ->options(collect(range(2, 5))->mapWithKeys(fn ($n) => [$n => Order::banglaDigits((string) $n).'টা'])->all())
                            ->placeholder('১টা (সবার নিয়ম)')
                            ->helperText('সাধারণ নিয়ম: প্রতি বেলায় (সকাল, দুপুর, বিকেল, রাত) একটাই খাবার। শুধু এই গৃহিণীকে বেশি দিতে চাইলে বেছে নিন।'),
                        // F110: when she is paid on the evening return round (she can change it in her app too)
                        Select::make('pay_cycle')->label('টাকা কখন নেবেন')->options(['daily' => 'প্রতিদিন', 'weekly' => 'সপ্তাহে একদিন', 'monthly' => 'মাসে একদিন'])->default('daily')->required()->live(), // F219: + monthly
                        Select::make('pay_weekday')->label('কোন বারে')->options(Kitchen::WEEKDAYS)
                            ->visible(fn ($get) => $get('pay_cycle') === 'weekly')->required(fn ($get) => $get('pay_cycle') === 'weekly'),
                        Select::make('pay_monthday')->label('মাসের কোন তারিখে')->options(array_combine(range(1, 28), array_map(fn ($d) => Order::banglaDigits((string) $d), range(1, 28))))->default(1)
                            ->visible(fn ($get) => $get('pay_cycle') === 'monthly')->required(fn ($get) => $get('pay_cycle') === 'monthly'),
                        TextInput::make('pickup_address')->label('পিকআপের ঠিকানা')->maxLength(255)
                            ->helperText('এলাকা ম্যানেজার এই ঠিকানা থেকে নিয়মিত গ্রাহকের খাবার তুলবেন। ক্রেতারা কখনো দেখেন না।'),
                        TextInput::make('bfsa_reg_no')->label('BFSA রেজিস্ট্রেশন নম্বর')->maxLength(50),
                        // F62: the home pin — link, current location, or address search
                        LocationField::make('where', 'বাসার লোকেশন')
                            ->afterStateHydrated(fn ($component, $record) => $component->state(
                                $record?->location ? sprintf('%.6f, %.6f', $record->location->lat, $record->location->lng) : null
                            ))
                            ->helperText('ক্রেতারা ঠিক বাসা দেখেন না, শুধু কাছাকাছি দূরত্ব। বদলালে নতুন পোস্ট থেকে লাগবে।'),
                    ]),
                // Owner (30 Dec): cooks send only the dish; the plate price is Dawat's unless she names her own.
                Section::make('প্লেটের দাম ও গৃহিণীর পাওনা')
                    ->description(fn () => 'বন্ধ থাকলে গৃহিণী শুধু খাবারের নাম পাঠান, প্লেটের দাম দাওয়াতের ঠিক করা ৳'.Order::banglaDigits((string) intdiv(FixedPlatePrice::paisa(), 100)).', আর তিনি প্রতি প্লেট নিচের ঠিক টাকাটা পান — দাওয়াতের অংশ বা বক্সের টাকা কাটা হয় না। চালু করলে আগের মতো: নিজে দাম বলেন, সেই দাম থেকে দাওয়াতের অংশ আর বক্সের টাকা কেটে বাকিটা পান। বদলালে আজ থেকে যেসব বক্সের টাকা এখনো দেওয়া হয়নি সেগুলোতে লাগে।')
                    ->schema([
                        Toggle::make('sets_price')->label('গৃহিণী নিজে দাম বলবেন')->live(),
                        // F266 (owner, 1 Jan)
                        Select::make('no_menu')->label('রাতে মেনু না দিলে')
                            ->options(fn () => ['' => 'সবার নিয়ম ('.NoAnswer::COOK[NoAnswer::rules()['cook']].')'] + NoAnswer::COOK)
                            ->default('')->selectablePlaceholder(false)->native(false)
                            ->formatStateUsing(fn ($state) => $state ?? '')
                            ->dehydrateStateUsing(fn ($state) => array_key_exists((string) $state, NoAnswer::COOK) ? $state : null),
                        // F262 (owner, 31 Dec)
                        TextInput::make('cook_pay_paisa')->label('প্রতি প্লেট গৃহিণী পাবেন (৳)')->numeric()->minValue(0)->maxValue(2000)->required()
                            ->default(120)
                            ->formatStateUsing(fn ($state) => $state === null ? 120 : intdiv((int) $state, 100))
                            ->dehydrateStateUsing(fn ($state) => (int) round(((float) $state) * 100))
                            ->hidden(fn ($get) => (bool) $get('sets_price')),
                    ]),
                // F56
                FeeFields::section('শুধু এই গৃহিণীর জন্য। খালি রাখলে এলাকার নিয়ম, এলাকারও না থাকলে "সবার জন্য" নিয়ম চলবে। নতুন বক্স থেকে লাগবে।'),
                Section::make('কোথায় দেখাবে (পরিধি)')
                    ->description('এই রান্নাঘরের পোস্ট কতদূর পর্যন্ত দেখাবে। বদলালে আজকের চালু পোস্ট আর পরের সব পোস্টে লাগবে।')
                    ->schema(ReachFields::make(relationship: true)),
                Section::make('যোগাযোগ')
                    ->description('পোস্টে কোন বাটন দেখাবে, আর ক্রেতা কোন নম্বরে যোগাযোগ করবে।')
                    ->schema([
                        Toggle::make('allow_call')->label('কল করা যাবে'),
                        Toggle::make('allow_message')->label('মেসেজ করা যাবে'),
                        Toggle::make('allow_comment')->label('কমেন্ট করা যাবে'),
                        Toggle::make('allow_order')->label('"নিতে চাই" দিয়ে অর্ডার করা যাবে'),
                        TextInput::make('contact_phone')
                            ->label('যোগাযোগের নম্বর (খালি রাখলে গৃহিণীর নিজের নম্বর)')
                            ->tel()
                            ->regex(PhoneNumber::PATTERN)
                            ->dehydrateStateUsing(fn (?string $state) => PhoneNumber::normalize($state)),
                        TextInput::make('contact_name')->label('যোগাযোগের নাম (যেমন এলাকা ম্যানেজারের নাম)')->maxLength(60),
                    ]),
            ]);
    }
}
