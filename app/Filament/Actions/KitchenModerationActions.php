<?php

namespace App\Filament\Actions;

use App\Enums\KitchenStatus;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Kitchens\SuspendKitchen;
use App\Services\Regular\PairingSuggester;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;

/** Approve / reject / suspend, shared by the kitchen table and view page. */
class KitchenModerationActions
{
    /** @return list<Action> */
    public static function make(): array
    {
        return [
            Action::make('approve')
                ->label('অনুমোদন দিন')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('অনুমোদনের আগে গৃহিণীর সাথে ফোনে কথা বলে নিশ্চিত হয়েছেন তো?')
                ->visible(fn (Kitchen $record) => $record->status !== KitchenStatus::Approved)
                // F57: a cook who signed up without a code is verified on the call.
                ->schema(fn (Kitchen $record) => LoginHelpActions::callCheckbox($record->user))
                ->action(function (Kitchen $record, array $data) {
                    LoginHelpActions::confirmCall($record->user, $data);
                    $record->approve(auth()->user());
                    Notification::make()->title('অনুমোদন দেওয়া হয়েছে')->success()->send();
                }),

            Action::make('reject')
                ->label('বাতিল করুন')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->schema([
                    Textarea::make('reason')->label('কারণ (গৃহিণী দেখতে পাবেন)')->required()->maxLength(255),
                ])
                ->visible(fn (Kitchen $record) => $record->status === KitchenStatus::Pending)
                ->action(function (Kitchen $record, array $data) {
                    $record->reject(auth()->user(), $data['reason']);
                    Notification::make()->title('বাতিল করা হয়েছে')->send();
                }),

            Action::make('suspend')
                ->label('সাময়িক বন্ধ')
                ->icon('heroicon-o-pause-circle')
                ->color('gray')
                ->modalWidth('2xl')
                // Owner (25 Dec, F243): her regular customers get another cook in the same form,
                // or go on the "জুটির অপেক্ষায়" list — nobody is left paired to a cook on hold.
                ->schema(fn (Kitchen $record) => [
                    Textarea::make('reason')->label('কারণ (গৃহিণী দেখতে পাবেন)')->required()->maxLength(255),
                    ...self::moveFields($record),
                ])
                ->modalDescription('আজ থেকে সামনের যত বক্স বুক আছে সব বাতিল হবে, ফিডের পোস্ট নেমে যাবে।')
                ->visible(fn (Kitchen $record) => $record->status === KitchenStatus::Approved)
                ->action(function (Kitchen $record, array $data) {
                    $r = app(SuspendKitchen::class)($record, auth()->user(), $data['reason'], $data['move'] ?? []);
                    Notification::make()->title('সাময়িক বন্ধ করা হয়েছে')->body(SuspendKitchen::summary($r))
                        ->{$r['full'] ? 'warning' : 'success'}()->persistent()->send();
                }),

            // F5: a cook asked to let buyers reach another number and chose admin approval.
            Action::make('approveContact')
                ->label('নম্বর অনুমোদন')
                ->icon('heroicon-o-phone')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('যোগাযোগের নম্বর অনুমোদন')
                ->modalDescription(fn (Kitchen $record) => "{$record->pending_contact_name} ({$record->pending_contact_phone}) — "
                    .'এই নম্বরে ফোন করে নিশ্চিত হয়েছেন তো যে তিনি রাজি?')
                ->visible(fn (Kitchen $record) => $record->pending_contact_method === 'admin')
                ->action(function (Kitchen $record) {
                    $record->confirmPendingContact('admin');
                    Notification::make()->title('নম্বর অনুমোদন দেওয়া হয়েছে')->success()->send();
                }),

            Action::make('rejectContact')
                ->label('নম্বর বাতিল')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (Kitchen $record) => $record->hasPendingContact())
                ->action(function (Kitchen $record) {
                    $record->clearPendingContact();
                    Notification::make()->title('নম্বরের অনুরোধ বাতিল')->send();
                }),
        ];
    }

    /** One picker per regular customer of hers: the nearest free cook is filled in. */
    private static function moveFields(Kitchen $kitchen): array
    {
        $rows = app(SuspendKitchen::class)->customers($kitchen);
        if ($rows->isEmpty()) {
            return [];
        }

        return [
            Section::make('তাঁর নিয়মিত গ্রাহকেরা — কার কাছে যাবেন')
                ->description('প্রত্যেকের জন্য কাছের যে গৃহিণীর জায়গা আছে তাঁকে বসানো আছে; বদলাতে পারেন, বা "জুটির অপেক্ষায়" রাখুন। নতুন গৃহিণী আজ পোস্ট দিয়ে থাকলে আজকের বক্সও সেখান থেকে বুক হবে।')
                ->schema($rows->map(function (array $row) {
                    $p = $row['pairing'];
                    $c = $p->customer;
                    $options = $row['cooks']->mapWithKeys(fn (array $cook) => [
                        $cook['kitchen']->id => $cook['kitchen']->display_name.' · '.PairingSuggester::distanceText($cook['distance_m']),
                    ])->all() + [SuspendKitchen::WAIT => 'জুটির অপেক্ষায় রাখুন'];

                    return Select::make('move.'.$p->id)
                        ->label(($c->user?->name ?? 'গ্রাহক').' — '.($c->area?->name ?? '').' · '.Order::banglaDigits((string) max(1, (int) $c->plates)).' প্লেট')
                        ->options($options)
                        ->default((string) array_key_first($options))
                        ->required()
                        ->native(false);
                })->all()),
        ];
    }
}
