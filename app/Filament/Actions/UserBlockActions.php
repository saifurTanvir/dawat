<?php

namespace App\Filament\Actions;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Kitchens\SuspendKitchen;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class UserBlockActions
{
    /** @return list<Action> */
    public static function make(): array
    {
        return [
            Action::make('block')
                ->label('বন্ধ করুন')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('এই নম্বর দিয়ে আর লগইন করা যাবে না, আর বর্তমান লগইনও বাতিল হবে।')
                ->visible(fn (User $record) => ! $record->isBlocked() && $record->id !== auth()->id()
                    // F69: only an admin may block one of Dawat's own team.
                    && (! $record->isTeam() || auth()->user()?->isAdmin()))
                ->action(function (User $record) {
                    $record->update(['status' => UserStatus::Blocked]);
                    $record->tokens()->delete();
                    // A blocked cook must stop receiving calls at once.
                    // Her regular customers go on the "জুটির অপেক্ষায়" list (F243); pick their new cook there.
                    $r = $record->kitchen?->isApproved()
                        ? app(SuspendKitchen::class)($record->kitchen, auth()->user(), 'ইউজার বন্ধ করা হয়েছে') : null;
                    Notification::make()->title('ইউজার বন্ধ করা হয়েছে')->body($r ? SuspendKitchen::summary($r) : null)->send();
                }),

            Action::make('unblock')
                ->label('আবার চালু করুন')
                ->icon('heroicon-o-check')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (User $record) => $record->isBlocked() && (! $record->isTeam() || auth()->user()?->isAdmin()))
                ->action(function (User $record) {
                    $record->update(['status' => UserStatus::Active]);
                    Notification::make()->title('ইউজার আবার চালু')->success()->send();
                }),

            // F29: lifted by hand after repeated no-shows paused "নিতে চাই".
            Action::make('allowOrders')
                ->label('"নিতে চাই" আবার চালু')
                ->icon('heroicon-o-shopping-bag')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (User $record) => $record->order_blocked_until?->isFuture() ?? false)
                ->action(function (User $record) {
                    $record->forceFill(['order_blocked_until' => null])->save();
                    Notification::make()->title('অর্ডার আবার চালু')->success()->send();
                }),
        ];
    }
}
