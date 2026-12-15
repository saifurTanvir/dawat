<?php

namespace App\Filament\Resources\FormLeads\Pages;

use App\Filament\Resources\FormLeads\FormLeadResource;
use App\Models\AppSetting;
use App\Services\Ads\LeadAds;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

class ManageFormLeads extends ManageRecords
{
    protected static string $resource = FormLeadResource::class;

    public function getSubheading(): ?string
    {
        $s = AppSetting::get('lead_ads');
        $last = isset($s['last_at']) ? Carbon::parse($s['last_at'])->diffForHumans() : 'এখনো আনা হয়নি';
        $line = 'ফেসবুক অ্যাডের ফর্মে যাঁরা নম্বর দিয়েছেন। নতুন লিড এলে ১ ঘণ্টার মধ্যে ফোন করুন, তারপর "কী হলো"-তে লিখুন। মেটা থেকে শেষ আনা: '.$last.'।';

        return filled($s['error'] ?? null) ? $line.' ⚠️ সমস্যা: '.$s['error'] : $line;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reconnect')->label('ফেসবুক দিয়ে আবার যুক্ত করুন')->icon(Heroicon::OutlinedLink)
                ->color('warning')
                ->visible(fn () => auth()->user()?->isAdmin() && filled(AppSetting::get('lead_ads')['error'] ?? null))
                ->url(fn () => route('admin.messenger.connect', ['back' => 'leads'])),
            Action::make('pull')->label('মেটা থেকে এখনই আনুন')->icon(Heroicon::OutlinedArrowPath)
                ->action(function (LeadAds $ads) {
                    $r = $ads->pull();
                    $r['ok']
                        ? Notification::make()->title('নতুন লিড: '.$r['new'])->success()->send()
                        : Notification::make()->title('আনা যায়নি')->body($r['error'])->danger()->send();
                }),
        ];
    }
}
