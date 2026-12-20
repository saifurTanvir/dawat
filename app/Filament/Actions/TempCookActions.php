<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\PairingTemp;
use App\Models\User;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\TempCook;
use App\Support\Roles;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Owner (20 Dec): "কয়েক দিন অন্য গৃহিণী" — and ending it early. Home and office customers alike. */
final class TempCookActions
{
    private static function may(): bool
    {
        return (bool) auth()->user()?->hasRole(Roles::ADMIN);
    }

    public static function open(Customer $c): ?PairingTemp
    {
        return PairingTemp::open()->where('customer_id', $c->id)->with(['kitchen', 'backKitchen'])->latest('id')->first();
    }

    public static function plan(): Action
    {
        return Action::make('tempCook')->label('কয়েক দিন অন্য গৃহিণী')->icon(Heroicon::OutlinedArrowsRightLeft)->color('warning')
            ->visible(fn (Customer $record) => self::may() && $record->pairing()->exists() && ! self::open($record))
            ->modalHeading(fn (Customer $record) => ($record->user?->name ?: 'গ্রাহক').' — কয়েক দিন অন্য গৃহিণী')
            ->modalDescription(fn (Customer $record) => 'এখনকার গৃহিণী: '.$record->pairing?->kitchen?->display_name.'। দিনগুলো শেষ হলে নিজে থেকেই আবার তাঁর কাছে ফিরবে। কাল থেকে শুরু হলে আজ বিকেলে ("কাল খাবার দেবেন?"-এর সময়) বদলায়, যাতে নতুন গৃহিণী কালকের রান্না ঠিক করতে পারেন।')
            ->fillForm(fn (Customer $record) => ['shahidar_id' => $record->pairing?->shahidar_id, 'from' => Carbon::parse(BookingPlanner::today())->addDay()->toDateString(), 'days' => 1, 'cover_price' => true])
            ->schema(fn (Customer $record) => [
                Select::make('kitchen_id')->label('কোন গৃহিণী')->required()->searchable()->live()
                    ->options(fn () => collect(CustomerResource::kitchenOptions($record))->except([$record->pairing?->kitchen_id])->all()),
                Select::make('shahidar_id')->label('এলাকা ম্যানেজার')->required()->searchable()
                    ->options(fn () => CustomerResource::shahidarOptions($record)),
                DatePicker::make('from')->label('কবে থেকে')->native(false)->required()->live()->minDate(BookingPlanner::today()),
                TextInput::make('days')->label('কত দিন')->numeric()->integer()->minValue(1)->maxValue(TempCook::MAX_DAYS)->required()->suffix('দিন'),
                Toggle::make('move_today')->label('আজকের বুক হওয়া বক্সও নতুন গৃহিণীর কাছে সরান')
                    ->helperText('আগের গৃহিণী আজ রান্না না করলে চালু করুন — তাঁর কাছে বুক হওয়া আজকের বক্স বাতিল হয়ে নতুন জনের কাছে বুক হবে। বন্ধ থাকলে আজকের বক্স আগের গৃহিণীর কাছেই থাকবে।')
                    ->visible(fn (Get $get) => $get('from') && Carbon::parse($get('from'))->toDateString() === BookingPlanner::today()),
                Toggle::make('cover_price')->label('বাড়তি দাম দাওয়াত দেবে')
                    ->helperText(function (Get $get) use ($record) {
                        $gap = ($k = Kitchen::find($get('kitchen_id'))) ? TempCook::priceGap($record, $k) : null;

                        return $gap ? 'নতুন গৃহিণীর প্লেট প্রায় ৳'.Order::banglaDigits((string) intdiv($gap['price'], 100)).', গ্রাহকের সর্বোচ্চ ৳'.Order::banglaDigits((string) intdiv($gap['max'], 100))
                            .' — চালু থাকলে এই দিনগুলোতে গ্রাহক ৳'.Order::banglaDigits((string) intdiv($gap['max'], 100)).'-এর বেশি দেবেন না, বাকিটা দাওয়াত দেবে (অফার)। বন্ধ থাকলে গ্রাহককে দামের প্রশ্ন যাবে।' : '';
                    })
                    ->visible(fn (Get $get) => ($k = Kitchen::find($get('kitchen_id'))) && TempCook::priceGap($record, $k) !== null),
                TextInput::make('reason')->label('কারণ')->required()->minLength(3)->maxLength(200)->placeholder('যেমন: মিলি আপা অসুস্থ'),
            ])
            ->modalSubmitActionLabel('ঠিক করুন')
            ->action(function (Customer $record, array $data, Action $action) {
                try {
                    $t = app(TempCook::class)->plan($record, Kitchen::findOrFail($data['kitchen_id']), User::findOrFail($data['shahidar_id']),
                        Carbon::parse($data['from'])->toDateString(), (int) $data['days'], (string) $data['reason'], auth()->user(),
                        (bool) ($data['move_today'] ?? false), (bool) ($data['cover_price'] ?? false));
                } catch (ValidationException $e) {
                    Notification::make()->title('হয়নি')->body(collect($e->errors())->flatten()->implode(' '))->danger()->send();
                    $action->halt();

                    return;
                }
                Notification::make()->title('ঠিক হয়েছে — '.$t->span().' '.$t->kitchen->display_name)
                    ->body($t->status === 'active' ? 'এখনই বদলেছে। সবাইকে জানানো হয়েছে।' : 'শুরুর দিনের আগের বিকেলে নিজে থেকে বদলাবে। সবাইকে জানানো হয়েছে।')->success()->send();
            });
    }

    public static function end(): Action
    {
        return Action::make('tempCookEnd')
            ->label(fn (Customer $record) => self::open($record)?->status === 'active' ? 'এখনই আগের গৃহিণীর কাছে ফেরান' : 'অস্থায়ী গৃহিণী বাতিল')
            ->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
            ->visible(fn (Customer $record) => self::may() && self::open($record) !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (Customer $record) => ($t = self::open($record)) ? $t->line().'। আজকের যে বক্স বুক হয়ে গেছে, সেগুলো যেমন আছে থাকবে।' : '')
            ->action(function (Customer $record) {
                if ($t = self::open($record)) {
                    app(TempCook::class)->finish($t, auth()->user(), 'আগেই শেষ করা হলো');
                    Notification::make()->title('হয়ে গেছে — সবাইকে জানানো হয়েছে')->success()->send();
                }
            });
    }
}
