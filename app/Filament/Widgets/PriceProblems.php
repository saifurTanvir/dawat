<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\CxIssue;
use App\Services\Cx\CxIssues;
use App\Services\Orders\BookingPlanner;
use App\Support\AdminFeatures;
use App\Support\BnDate;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * F225 (owner, 19 Dec): meals held up by their price, at the very top of the dashboard for
 * Customer Experience — before anything else, until someone has dealt with each one.
 */
class PriceProblems extends TableWidget
{
    protected static ?int $sort = -10;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = '🔴 আগে দেখুন: দামের কারণে খাবার আটকে';

    public static function canView(): bool
    {
        // Always there for Customer Experience, so they know it is clear when it is empty.
        return AdminFeatures::allows(static::class);
    }

    private static function query(): Builder
    {
        // Owner (1 Jan): flat-price customers are never held up by a price, so theirs don't show.
        return CxIssue::query()->where('kind', 'price')->where('status', 'open')
            ->whereDate('service_date', '>=', BookingPlanner::today())
            ->where(fn (Builder $q) => $q->whereNull('customer_id')->orWhereHas('customer', fn (Builder $c) => $c->where('price_mode', 'dynamic')));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => self::query()->with(['customer.user', 'kitchen', 'order']))
            ->defaultSort('created_at')
            ->poll('30s')
            ->paginated([10])
            ->emptyStateHeading('এখন দামের কারণে কোনো খাবার আটকে নেই ✅')
            ->emptyStateDescription('কোনো গ্রাহকের খাবারের দাম তাঁর সীমার বেশি হলে এখানে সবার আগে আসবে।')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->columns([
                TextColumn::make('title')->label('কী হয়েছে')->weight('bold')->color('danger')->wrap()
                    ->description(fn (CxIssue $i) => $i->body),
                TextColumn::make('when')->label('কবে')
                    ->state(fn (CxIssue $i) => BnDate::day($i->service_date).($i->meal_slot ? ' · '.$i->meal_slot->label() : '')),
                TextColumn::make('customer.user.name')->label('গ্রাহক')
                    ->description(fn (CxIssue $i) => $i->customer?->user?->phone)
                    ->url(fn (CxIssue $i) => $i->customer ? CustomerResource::getUrl('view', ['record' => $i->customer]) : null),
                TextColumn::make('created_at')->label('এসেছে')->since(),
            ])
            ->recordActions([
                Action::make('call')->label('ফোন')->icon(Heroicon::OutlinedPhone)->color('success')
                    ->visible(fn (CxIssue $i) => filled($i->customer?->user?->phone))
                    ->url(fn (CxIssue $i) => 'tel:'.$i->customer->user->phone),
                Action::make('yes')->label('গ্রাহক রাজি — বুক করুন')->icon(Heroicon::OutlinedCheck)->color('primary')
                    ->visible(fn (CxIssue $i) => $i->order?->status === OrderStatus::Asking)
                    ->requiresConfirmation()
                    ->action(function (CxIssue $record) {
                        app(BookingPlanner::class)->accept($record->order);
                        Notification::make()->title('বক্স বুক হলো')->success()->send();
                    }),
                Action::make('box')->label('বক্স / অফার')->icon(Heroicon::OutlinedGift)->color('gray')
                    ->visible(fn (CxIssue $i) => $i->order !== null)
                    ->url(fn (CxIssue $i) => OrderResource::getUrl('view', ['record' => $i->order])),
                Action::make('handle')->label('ব্যবস্থা হয়েছে')->icon(Heroicon::OutlinedCheckCircle)->color('gray')
                    ->schema([Textarea::make('note')->label('কী করা হলো')->required()->maxLength(300)->rows(2)
                        ->placeholder('যেমন: ফোন করেছি, আজ অফারে নিলেন; সীমা ৳২০০ করা হলো; অন্য গৃহিণীর খাবার গেল')])
                    ->action(function (CxIssue $record, array $data) {
                        CxIssues::handle($record, auth()->user(), $data['note']);
                        Notification::make()->title('শেষ হলো')->success()->send();
                    }),
            ]);
    }
}
