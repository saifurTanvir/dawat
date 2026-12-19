<?php

namespace App\Filament\Pages;

use App\Console\Commands\OpsBackup;
use App\Enums\KitchenStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Support\FeatureGate;
use App\Models\AppSetting;
use App\Models\Kitchen;
use App\Models\OpsHeartbeat;
use App\Services\Geo\Zones;
use App\Services\Messenger\Graph;
use App\Support\DhakaTime;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * F78: is the Messenger / WhatsApp reply loop working right now? Each loop checks in
 * (POST /admin-tools/heartbeat); a loop silent for 30 minutes shows as stopped.
 * Admins, and staff whose role has "যোগাযোগ ও ফলো-আপ" (F178). Refreshes itself every minute.
 */
class OpsStatus extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.ops-status';

    protected static ?string $slug = 'status';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?string $navigationLabel = 'উত্তরের অবস্থা';

    protected static string|\UnitEnum|null $navigationGroup = 'হিসাব ও রিপোর্ট';

    protected static ?string $title = 'উত্তর দেওয়ার কাজ চলছে কিনা';

    protected static ?int $navigationSort = 3;

    protected ?string $subheading = 'Messenger আর WhatsApp-এ মেসেজের উত্তর দেওয়ার কাজ এখন চলছে কিনা, আজ কতজনকে উত্তর দেওয়া হলো, কতজন বাকি। পাতা নিজে থেকে প্রতি মিনিটে নতুন হয়।';

    protected function getViewData(): array
    {
        $today = DhakaTime::startOfDay();

        $channels = OpsHeartbeat::summary();

        $approved = Kitchen::query()->where('status', KitchenStatus::Approved);

        return [
            'channels' => $channels,
            'tokenProblem' => Graph::tokenProblem(), // F85
            'recent' => OpsHeartbeat::query()->latest('id')->limit(15)->get(),
            // F83: the WhatsApp checks of the last two days, each with what was found and done.
            'waChecks' => OpsHeartbeat::query()->where('channel', 'whatsapp')->where('created_at', '>=', $today->copy()->subDay())->latest('id')->limit(40)->get(),
            'kitchensToday' => Kitchen::query()->where('created_at', '>=', $today)->count(),
            'kitchensTotal' => (clone $approved)->count(),
            'pinless' => (clone $approved)->whereNull('location')->count(),
            'platesKnown' => (clone $approved)->whereNotNull('daily_plates')->count(),
            // F124: each count opens the kitchen list with the same filter ticked.
            'kitchenLinks' => [
                'today' => self::kitchensUrl(['joined_today' => ['isActive' => true]]),
                'total' => self::kitchensUrl(['status' => ['value' => KitchenStatus::Approved->value]]),
                'pinless' => self::kitchensUrl(['status' => ['value' => KitchenStatus::Approved->value], 'no_pin' => ['isActive' => true]]),
                'plates' => self::kitchensUrl(['status' => ['value' => KitchenStatus::Approved->value], 'plates_known' => ['isActive' => true]]),
            ],
            'bn' => fn ($n) => Zones::bn($n),
            // F163: the nightly backup to Google Drive.
            'backup' => AppSetting::get(OpsBackup::KEY),
        ];
    }

    /** @param  array<string, array<string, mixed>>  $filters */
    public static function kitchensUrl(array $filters): string
    {
        return KitchenResource::getUrl('index', ['filters' => $filters]);
    }
}
