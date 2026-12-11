<?php

namespace App\Filament\Resources\BotFactChanges\Pages;

use App\Filament\Resources\BotFactChanges\BotFactChangeResource;
use Filament\Resources\Pages\ManageRecords;

class ManageBotFactChanges extends ManageRecords
{
    protected static string $resource = BotFactChangeResource::class;

    public function getSubheading(): ?string
    {
        return auth()->user()?->isAdmin()
            ? 'স্টাফ বটের জ্ঞানে কিছু যোগ বা বদল করলে এখানে আসে। অনুমোদন দিলে তবেই বট নতুন লেখাটা বলে।'
            : 'আপনার অনুরোধগুলো। অ্যাডমিন অনুমোদন দিলে তবেই বট নতুন লেখাটা বলবে।';
    }
}
