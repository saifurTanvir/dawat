<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Services\Contacts\DawatContacts;
use App\Support\AdminFeatures;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * F147 (owner, 4 Dec): put every Dawat person in the team member's phone contacts,
 * so calls and WhatsApp show "দাওয়াত গৃহিণী · নাম · এলাকা". Each team member makes
 * their own contacts password here and adds it once to DAVx5 on Android.
 */
class PhoneContactsPage extends Page
{
    use InAdminMenu; // owner, 19 Dec: group, order, name from App\Support\AdminMenu

    protected string $view = 'filament.pages.phone-contacts';

    protected static ?string $slug = 'phone-contacts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static ?string $navigationLabel = 'ফোনে কন্টাক্ট';

    protected static string|\UnitEnum|null $navigationGroup = 'হিসাব ও রিপোর্ট';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'ফোনে দাওয়াতের সবার নাম';

    protected ?string $subheading = 'কেউ ফোন বা WhatsApp-এ কল দিলে নাম দেখাবে, যেমন "দাওয়াত গৃহিণী · রহিমা · উত্তর বাড্ডা"। নতুন কেউ যোগ হলে বা কিছু বদলালে ফোনে নিজে থেকে বদলায়।';

    /** Shown once, right after it is made. */
    public ?string $newPassword = null;

    public static function canAccess(): bool
    {
        // F178 (owner, 10 Dec): given from a staff role ("যোগাযোগ ও ফলো-আপ"), like every other menu
        return AdminFeatures::allows(static::class);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('makePassword')
                ->label(fn () => auth()->user()->contacts_token ? 'নতুন পাসওয়ার্ড বানান' : 'পাসওয়ার্ড বানান')
                ->icon(Heroicon::OutlinedKey)
                ->requiresConfirmation(fn () => (bool) auth()->user()->contacts_token)
                ->modalDescription('আগের পাসওয়ার্ড আর চলবে না — ফোনে নতুনটা বসাতে হবে।')
                ->action(function () {
                    $plain = Str::password(16, symbols: false);
                    auth()->user()->forceFill(['contacts_token' => hash('sha256', $plain)])->save();
                    $this->newPassword = $plain;
                }),
            Action::make('stop')
                ->label('বন্ধ করুন')
                ->color('danger')
                ->visible(fn () => (bool) auth()->user()->contacts_token)
                ->requiresConfirmation()
                ->modalDescription('আপনার ফোন আর নতুন কন্টাক্ট পাবে না। ফোন থেকে মুছতে DAVx5-এ অ্যাকাউন্টটা মুছে দিন।')
                ->action(function () {
                    auth()->user()->forceFill(['contacts_token' => null])->save();
                    $this->newPassword = null;
                }),
        ];
    }

    protected function getViewData(): array
    {
        return [
            'server' => url('/dav/'),
            'username' => auth()->user()->phone,
            'hasPassword' => (bool) auth()->user()->contacts_token,
            'count' => count(app(DawatContacts::class)->all()),
        ];
    }
}
