<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Actions\CloneActions;
use App\Filament\Actions\DayOverrideActions;
use App\Filament\Actions\LoginHelpActions;
use App\Filament\Actions\OfferActions;
use App\Filament\Actions\PersonalCutoffsAction;
use App\Filament\Actions\RemarkActions;
use App\Filament\Actions\RemovalActions;
use App\Filament\Actions\TempCookActions;
use App\Filament\Actions\ViewAsAction;
use App\Filament\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAsAction::make(fn ($record) => $record->user, 'গ্রাহকের অ্যাপ দেখুন', 'customer'),
            LoginHelpActions::group(fn ($record) => $record->user),
            OfferActions::grant(), // F213
            OfferActions::stopGrant(),
            DayOverrideActions::customer(), // F176
            PersonalCutoffsAction::make(), // F177
            RemarkActions::add(fn ($record) => $record->user),
            CustomerResource::pairAction(),
            TempCookActions::plan(), // owner, 20 Dec
            TempCookActions::end(),
            CustomerResource::pinAction(),
            CloneActions::customer(), // F155
            CustomerResource::bookNowAction(),
            CustomerResource::issueBillAction(),
            CustomerResource::pauseAction(),
            CustomerResource::stopAction(),
            RemovalActions::unpair(),
            RemovalActions::restart(),
            RemovalActions::deleteCustomer(),
        ];
    }
}
