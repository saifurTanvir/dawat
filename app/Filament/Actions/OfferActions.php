<?php

namespace App\Filament\Actions;

use App\Models\Offer;
use App\Models\Order;
use App\Services\Money\Offers;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
}
