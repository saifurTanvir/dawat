<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Enums\CustomerStatus;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('নতুন গ্রাহক')
                ->schema(CustomerResource::createFields())
                ->using(fn (array $data) => CustomerResource::createCustomer($data)),
        ];
    }

    /** Owner (21 Dec): who eats with us first; waiting, follow-ups, and those who said no each on their own tab. */
    public function getTabs(): array
    {
        $bn = fn (int $n) => Order::banglaDigits((string) $n);
        $due = Customer::query()->where('status', '!=', CustomerStatus::Active)
            ->whereHas('user.remarks', fn (Builder $r) => $r->due())->count();

        return [
            'paired' => Tab::make('জুটিতে আছেন')->badge($bn(Customer::where('status', CustomerStatus::Active)->count()))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CustomerStatus::Active)),
            'waiting' => Tab::make('জুটির অপেক্ষায়')->badge($bn(Customer::where('status', CustomerStatus::Waiting)->count()))->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CustomerStatus::Waiting)),
            'followup' => Tab::make('ফলো-আপ')->badge($due ? $bn($due).' আজ' : null)->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', '!=', CustomerStatus::Active)
                    ->whereHas('user.remarks', fn (Builder $r) => $r->open())
                    ->reorder()->orderBy(CustomerResource::nextFollowUpQuery())),
            'declined' => Tab::make('খাবার নেবেন না')->badge($bn(Customer::where('status', CustomerStatus::Stopped)->count()))->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CustomerStatus::Stopped)),
            'all' => Tab::make('সব'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'paired';
    }
}
