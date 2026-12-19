<?php

namespace App\Filament\Actions;

use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Services\Money\Offers;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** F211: an admin puts an offer on one meal's box (or takes it off). */
class OfferActions
{
    public static function apply(): Action
    {
        return Action::make('offer')
            ->label(fn (Order $record) => $record->offer_id ? 'অফার বদলান' : 'অফার')
            ->icon(Heroicon::OutlinedGift)->color('success')
            ->visible(fn (Order $record) => auth()->user()?->isAdmin() && $record->paid_at === null && $record->bill_id === null
                && ! in_array($record->status->value, ['cancelled'], true))
            ->fillForm(fn (Order $record) => ['offer_id' => $record->offer_id])
            ->schema([
                Select::make('offer_id')->label('অফার')->placeholder('অফার নেই')->native(false)
                    ->options(fn (Order $record) => Offer::where('active', true)->orWhere('id', $record->offer_id)->orderByDesc('id')->get()
                        ->mapWithKeys(fn (Offer $o) => [$o->id => $o->name.' — '.$o->summary()])->all())
                    ->helperText('গ্রাহক কমানো দাম দেখবেন ও দেবেন; গৃহিণী, রাইডার, অপারেশন হেড আগের হিসাবেই পাবেন।'),
            ])
            ->action(function (Order $record, array $data) {
                $offer = filled($data['offer_id'] ?? null) ? Offer::find($data['offer_id']) : null;
                $order = app(Offers::class)->apply($record, $offer, auth()->user());
                $tk = fn (int $p) => '৳'.Order::banglaDigits((string) intdiv($p, 100));
                Notification::make()->success()
                    ->title($offer ? 'অফার দেওয়া হলো' : 'অফার তুলে নেওয়া হলো')
                    ->body($offer ? 'গ্রাহক দেবেন '.$tk($order->totalPaisa()).' (ছাড় '.$tk(-$order->offer_paisa).')'
                        .($order->cook_offer_paisa ? ', গৃহিণীর ফি ছাড় '.$tk($order->cook_offer_paisa) : '') : null)
                    ->send();
            });
    }

    /** F213: give an offer for some days to a customer (their discount) or a cook (Dawat's fee waived). */
    public static function grant(): Action
    {
        return Action::make('grantOffer')
            ->label(fn ($record) => self::running($record) ? 'অফার ('.Order::banglaDigits((string) self::running($record)).'টা চলছে)' : 'কয়েক দিনের অফার')
            ->icon(Heroicon::OutlinedGift)->color('success')
            ->visible(fn () => auth()->user()?->isAdmin())
            ->modalHeading(fn ($record) => $record instanceof Kitchen ? 'গৃহিণীকে কয়েক দিনের অফার' : 'গ্রাহককে কয়েক দিনের অফার')
            ->modalDescription(fn ($record) => self::runningText($record))
            ->schema(fn ($record) => [
                Select::make('offer_id')->label('অফার')->required()->native(false)
                    ->options(Offer::where('active', true)->orderByDesc('id')->get()
                        ->filter(fn (Offer $o) => $record instanceof Kitchen ? $o->cook_fee_pct > 0 : $o->forCustomer())
                        ->mapWithKeys(fn (Offer $o) => [$o->id => $o->name.' — '.$o->summary()])->all())
                    ->helperText($record instanceof Kitchen
                        ? 'গৃহিণীর জন্য শুধু "দাওয়াতের ফিতে ছাড়" কাজে লাগে — তাঁর সব বক্সে, যে গ্রাহকেরই হোক।'
                        : 'গ্রাহকের জন্য খাবার আর ডেলিভারির ছাড় বা প্লেটের সর্বোচ্চ দাম — এই দিনগুলোর সব বেলার বক্সে। গ্রাহকের "প্লেট সর্বোচ্চ" দামের সঙ্গে মেলানোর সময়ও অফারের পরের দাম ধরা হয়, তাই বক্স আটকে থাকে না।'),
                DatePicker::make('from')->label('কবে থেকে')->default(now('Asia/Dhaka')->toDateString())->required()->native(false),
                TextInput::make('days')->label('কত দিন')->numeric()->integer()->minValue(1)->maxValue(366)->default(7)->required()->suffix('দিন')
                    ->helperText('৭ = এক সপ্তাহ, ৩০ = এক মাস। এর মধ্যে পরে যে বক্স তৈরি হবে সেগুলোতেও নিজে থেকে বসবে।'),
            ])
            ->action(function ($record, array $data) {
                $offer = Offer::findOrFail($data['offer_id']);
                $g = app(Offers::class)->grant($offer, $record, $data['from'], (int) $data['days'], auth()->user());
                Notification::make()->success()->title('অফার দেওয়া হলো')->body($g->text())->send();
            });
    }

    /** F213: stop one of the running offers from today. */
    public static function stopGrant(): Action
    {
        return Action::make('stopOffer')->label('অফার থামান')->icon(Heroicon::OutlinedNoSymbol)->color('gray')
            ->visible(fn ($record) => auth()->user()?->isAdmin() && self::running($record) > 0)
            ->modalDescription('আজ থেকে অফারটা আর বসবে না; আজ বা পরের যে বক্সে বসেছে (টাকা নেওয়া, বিল বা গৃহিণীকে পরিশোধ না হয়ে থাকলে) সেখান থেকেও উঠে যাবে। আগের দিনের হিসাব থাকবে।')
            ->schema(fn ($record) => [
                Select::make('grant_id')->label('কোন অফার')->required()->native(false)
                    ->options(self::current($record)->mapWithKeys(fn (OfferGrant $g) => [$g->id => $g->text()])->all()),
            ])
            ->action(function ($record, array $data) {
                $g = self::current($record)->firstWhere('id', (int) $data['grant_id']);
                if ($g) {
                    app(Offers::class)->stop($g);
                    Notification::make()->title('অফার থামানো হলো')->success()->send();
                }
            });
    }

    private static function current($record)
    {
        return $record instanceof Customer || $record instanceof Kitchen ? Offers::current($record) : collect();
    }

    private static function running($record): int
    {
        return self::current($record)->count();
    }

    private static function runningText($record): ?string
    {
        $g = self::current($record);

        return $g->isEmpty() ? null : 'এখন চলছে: '.$g->map(fn (OfferGrant $x) => $x->text())->implode('; ').'। থামাতে "অফার থামান"।';
    }
}
