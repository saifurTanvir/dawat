<?php

namespace App\Filament\Resources\CxIssues;

use App\Filament\Actions\RemarkActions;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\CxIssues\Pages\ManageCxIssues;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Support\FeatureGate;
use App\Models\CxIssue;
use App\Models\Order;
use App\Services\Cx\CxIssues;
use App\Support\BnDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * F188 (owner, 12 Dec): "সমস্যা ও অনুরোধ" — a customer not eating, a cook not cooking,
 * food not liked, guest meals. Customer Experience calls, writes remarks, does what is
 * needed (the customer's or cook's page has "আজ/কাল বদলান") and closes it.
 */
class CxIssueResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = CxIssue::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = 'গ্রাহক সেবা';

    protected static ?string $navigationLabel = 'সমস্যা ও অনুরোধ';

    protected static ?string $modelLabel = 'সমস্যা';

    protected static ?string $pluralModelLabel = 'সমস্যা ও অনুরোধ';

    protected static ?string $slug = 'cx-issues';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $open = CxIssue::where('status', 'open')->count();

        return $open ? Order::banglaDigits((string) $open) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer.user', 'kitchen.user', 'handler']))
            // F225: open price problems first, then newest.
            ->defaultSort(fn (Builder $query) => $query->orderByRaw("(kind = 'price' AND status = 'open') DESC")->orderByDesc('created_at'))
            ->poll('30s')
            ->columns([
                TextColumn::make('kind')->label('কী')->badge()
                    ->formatStateUsing(fn (string $state) => CxIssue::KINDS[$state][0] ?? $state)
                    ->color(fn (string $state) => CxIssue::KINDS[$state][1] ?? 'gray'),
                TextColumn::make('title')->label('সমস্যা')->weight('semibold')->wrap()
                    ->description(fn (CxIssue $i) => $i->body)->searchable(['title', 'body']),
                TextColumn::make('when')->label('কবে')
                    ->state(fn (CxIssue $i) => $i->service_date ? BnDate::day($i->service_date).($i->meal_slot ? ' · '.$i->meal_slot->label() : '') : '—'),
                TextColumn::make('customer.user.name')->label('গ্রাহক')->placeholder('—')
                    ->description(fn (CxIssue $i) => $i->customer?->user?->phone)
                    ->url(fn (CxIssue $i) => $i->customer ? CustomerResource::getUrl('view', ['record' => $i->customer]) : null),
                TextColumn::make('kitchen.display_name')->label('গৃহিণী')->placeholder('—')
                    ->description(fn (CxIssue $i) => $i->kitchen?->user?->phone)
                    ->url(fn (CxIssue $i) => $i->kitchen ? KitchenResource::getUrl('view', ['record' => $i->kitchen]) : null),
                TextColumn::make('status')->label('অবস্থা')->badge()
                    ->formatStateUsing(fn (string $state, CxIssue $i) => $state === 'open' ? 'খোলা' : 'শেষ'.($i->handler ? ' · '.$i->handler->name : ''))
                    ->color(fn (string $state) => $state === 'open' ? 'danger' : 'success')
                    ->description(fn (CxIssue $i) => $i->note),
                TextColumn::make('created_at')->label('এসেছে')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('অবস্থা')->options(['open' => 'খোলা', 'handled' => 'শেষ'])->default('open'),
                SelectFilter::make('kind')->label('কী')->options(collect(CxIssue::KINDS)->map(fn ($kind) => $kind[0])->all()),
            ])
            ->recordActions([
                Action::make('callCustomer')->label('গ্রাহককে ফোন')->icon(Heroicon::OutlinedPhone)->color('success')
                    ->visible(fn (CxIssue $i) => filled($i->customer?->user?->phone))
                    ->url(fn (CxIssue $i) => 'tel:'.$i->customer->user->phone),
                Action::make('handle')->label('ব্যবস্থা হয়েছে')->icon(Heroicon::OutlinedCheckCircle)->color('primary')
                    ->visible(fn (CxIssue $i) => $i->status === 'open')
                    ->schema([Textarea::make('note')->label('কী করা হলো')->required()->maxLength(300)->rows(2)
                        ->placeholder('যেমন: ফোন করেছি, কাল থেকে আবার নেবেন; আজ অন্য গৃহিণীর খাবার দিলাম')])
                    ->modalSubmitActionLabel('শেষ করুন')
                    ->action(function (CxIssue $record, array $data) {
                        CxIssues::handle($record, auth()->user(), $data['note']);
                        Notification::make()->title('শেষ হলো')->success()->send();
                    }),
                ActionGroup::make([
                    Action::make('callCook')->label('গৃহিণীকে ফোন')->icon(Heroicon::OutlinedPhone)
                        ->visible(fn (CxIssue $i) => filled($i->kitchen?->user?->phone))
                        ->url(fn (CxIssue $i) => 'tel:'.$i->kitchen->user->phone),
                    RemarkActions::add(fn (CxIssue $i) => $i->customer?->user, 'remarkCustomer')->label('গ্রাহকের রিমার্কস'),
                    RemarkActions::add(fn (CxIssue $i) => $i->kitchen?->user, 'remarkCook')->label('গৃহিণীর রিমার্কস'),
                    Action::make('change')->label('আজ/কাল বদলান (গ্রাহকের পাতা)')->icon(Heroicon::OutlinedCalendarDays)
                        ->visible(fn (CxIssue $i) => $i->customer !== null)
                        ->url(fn (CxIssue $i) => CustomerResource::getUrl('view', ['record' => $i->customer])),
                    Action::make('reopen')->label('আবার খুলুন')->icon(Heroicon::OutlinedArrowUturnLeft)
                        ->visible(fn (CxIssue $i) => $i->status !== 'open')
                        ->action(fn (CxIssue $record) => $record->forceFill(['status' => 'open', 'handled_at' => null, 'handled_by' => null])->save()),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageCxIssues::route('/')];
    }
}
