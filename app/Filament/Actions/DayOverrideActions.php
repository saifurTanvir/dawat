<?php

namespace App\Filament\Actions;

use App\Enums\MealSlot;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Services\Exceptions\DayOverride;
use App\Services\Kitchens\CookDay;
use App\Services\Money\FixedPlatePrice;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * F176: "আজ/কাল বদলান" — the admin changes a cook's or a customer's today or tomorrow
 * outside the usual times. A reason is required; the person is told.
 */
final class DayOverrideActions
{
    private static function slots(): array
    {
        return collect(CookDay::SLOTS)->mapWithKeys(fn (MealSlot $s) => [$s->value => $s->label()])->all();
    }

    private static function attempt(Action $action, Closure $do, string $done): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            Notification::make()->title('হয়নি')->body(collect($e->errors())->flatten()->implode(' '))->danger()->send();
            $action->halt();

            return;
        }
        Notification::make()->title($done)->success()->send();
    }

    /** What the price box starts with: today's post, tomorrow's menu, else her last price. */
    private static function priceFor(Kitchen $kitchen, ?string $day, ?string $slot): ?int
    {
        if (! $slot) {
            return null;
        }
        $s = MealSlot::from($slot);
        $paisa = $day === 'today'
            ? CookDay::todayPost($kitchen, $s)?->price_paisa
            : CookMenu::for($kitchen, CookDay::now()->addDay()->toDateString(), $s)?->price_paisa;
        $paisa ??= CookDay::price($kitchen, $s);

        return $paisa ? intdiv((int) $paisa, 100) : null;
    }

    public static function kitchen(): Action
    {
        return Action::make('dayOverride')
            ->label('আজ/কাল বদলান')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('warning')
            ->visible(fn (Kitchen $record) => $record->isApproved() && DayOverride::mayKitchen(auth()->user(), $record))
            ->modalHeading('গৃহিণীর আজ/কাল — সময়ের বাইরে')
            ->modalDescription('সময় পেরিয়ে গেলেও বদলানো যায়। গৃহিণী, আর দরকার হলে গ্রাহক ফোনে জানবেন।')
            ->fillForm(fn (Kitchen $record) => ['day' => 'today', 'meal_slot' => 'lunch', 'serve' => 'yes', 'price_taka' => self::priceFor($record, 'today', 'lunch'),
                'title' => CookDay::todayPost($record, MealSlot::Lunch)?->title])
            ->schema(fn (Kitchen $record) => [
                Radio::make('day')->label('কবে')->options(['today' => 'আজ', 'tomorrow' => 'কাল'])->inline()->required()->live(),
                Radio::make('meal_slot')->label('কোন বেলা')->options(self::slots())->inline()->required()->live()
                    ->hidden(fn (Get $get) => $get('day') === 'tomorrow' && $get('serve') === 'no'),
                Radio::make('serve')->label('খাবার দেবেন?')->options(['yes' => 'হ্যাঁ — খাবার/দাম ঠিক করুন', 'no' => 'না'])->required()->live()
                    ->helperText(fn (Get $get) => $get('day') === 'today'
                        ? ($get('serve') === 'no' ? 'এই বেলার বুক হওয়া বক্স বাতিল হবে, গ্রাহক জানবেন।' : 'পোস্ট থাকলে খাবার/দাম বদলাবে (রওনা হয়নি এমন বক্সেও); না থাকলে আজ পোস্ট হয়ে গ্রাহকের বক্স বুক হবে।')
                        : ($get('serve') === 'no' ? 'কাল সারাদিন খাবার দেবেন না।' : 'কালকের খাবার/দাম; গ্রাহককে জানানো হয়ে থাকলে নতুনটা আবার জানবেন।')),
                TextInput::make('title')->label('কী রান্না')->minLength(2)->maxLength(100)
                    ->required(fn (Get $get) => $get('serve') === 'yes')->visible(fn (Get $get) => $get('serve') === 'yes'),
                TextInput::make('price_taka')->label('প্লেটের দাম (৳)')->numeric()->minValue(1)->maxValue(2000)
                    ->placeholder(fn (Get $get) => (string) (self::priceFor($record, $get('day'), $get('meal_slot')) ?? ''))
                    ->required(fn (Get $get) => $get('serve') === 'yes' && ! FixedPlatePrice::applies($record))->visible(fn (Get $get) => $get('serve') === 'yes')
                    ->helperText(fn () => FixedPlatePrice::applies($record) ? 'খালি রাখলে দাওয়াতের ঠিক করা দাম।' : null),
                TextInput::make('reason')->label('কারণ')->required()->minLength(3)->maxLength(200),
            ])
            ->modalSubmitActionLabel('বদলান')
            ->action(function (Kitchen $record, array $data, Action $action) {
                $o = app(DayOverride::class);
                $by = auth()->user();
                $slot = MealSlot::from($data['meal_slot'] ?? 'lunch');
                $price = (int) ($data['price_taka'] ?? 0) * 100 ?: (FixedPlatePrice::applies($record) ? FixedPlatePrice::paisa() : 0); // F257
                self::attempt($action, fn () => match ([$data['day'], $data['serve']]) {
                    ['tomorrow', 'no'] => $o->cookTomorrow($record, false, $by, $data['reason']),
                    ['tomorrow', 'yes'] => $o->cookTomorrowMenu($record, $slot, $data['title'], $price, $by, $data['reason']),
                    ['today', 'no'] => $o->cookTodayOff($record, $slot, $by, $data['reason']),
                    default => $o->cookToday($record, $slot, $data['title'], $price, $by, $data['reason']),
                }, 'বদলানো হয়েছে — গৃহিণীকে জানানো হয়েছে');
            });
    }

    public static function customer(): Action
    {
        return Action::make('dayOverride')
            ->label('আজ/কাল বদলান')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('warning')
            ->visible(fn (Customer $record) => $record->pairing()->exists() && DayOverride::mayCustomer(auth()->user(), $record))
            ->modalHeading('গ্রাহকের আজ/কাল — সময়ের বাইরে')
            ->modalDescription('সময় পেরিয়ে গেলেও, বা ওনার দিন না হলেও। গৃহিণীর পোস্ট ভরা থাকলে প্লেট বাড়িয়ে বক্স বুক হবে।')
            ->fillForm(['day' => 'today', 'meal_slot' => 'lunch', 'taking' => 'yes'])
            ->schema([
                Radio::make('day')->label('কবে')->options(['today' => 'আজ', 'tomorrow' => 'কাল'])->inline()->required(),
                Radio::make('meal_slot')->label('কোন বেলা')->options(self::slots())->inline()->required(),
                Radio::make('taking')->label('খাবেন?')->options(['yes' => 'হ্যাঁ, খাবেন', 'no' => 'না, খাবেন না'])->inline()->required(),
                TextInput::make('reason')->label('কারণ')->required()->minLength(3)->maxLength(200),
            ])
            ->modalSubmitActionLabel('বদলান')
            ->action(function (Customer $record, array $data, Action $action) {
                $o = app(DayOverride::class);
                $slot = MealSlot::from($data['meal_slot']);
                $taking = $data['taking'] === 'yes';
                self::attempt($action, fn () => $data['day'] === 'today'
                    ? $o->customerToday($record, $slot, $taking, auth()->user(), $data['reason'])
                    : $o->customerTomorrow($record, $slot, $taking, auth()->user(), $data['reason']),
                    'বদলানো হয়েছে — গ্রাহককে জানানো হয়েছে');
            });
    }
}
