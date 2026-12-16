<?php

namespace App\Filament\Resources\ActivityLogs\Pages;

use App\Filament\Pages\StaffActivityPage;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListActivityLogs extends ListRecords
{
    protected static string $resource = ActivityLogResource::class;

    public function getSubheading(): ?string
    {
        return 'অ্যাডমিন, স্টাফ আর এলাকা ম্যানেজারদের লগইন, ভুল লগইন, খোলা পাতা আর প্রতিটি তৈরি/বদল/মোছা — আগের ও নতুন মানসহ। পাসওয়ার্ড বা টোকেন কখনো লেখা হয় না। ১৮০ দিনের বেশি পুরনো লগ মাসে মাসে ফাইলে চলে যায় (ব্যাকআপেও থাকে)।';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('staff')->label('কে কতটা ঢুকছেন')->icon(Heroicon::OutlinedUserGroup)
                ->url(StaffActivityPage::getUrl()),
        ];
    }
}
