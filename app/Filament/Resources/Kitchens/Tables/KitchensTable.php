<?php

namespace App\Filament\Resources\Kitchens\Tables;

use App\Enums\KitchenStatus;
use App\Filament\Actions\CloneActions;
use App\Filament\Actions\KitchenModerationActions;
use App\Filament\Actions\PostForCookActions;
use App\Filament\Actions\RemarkActions;
use App\Filament\Actions\RemovalActions;
use App\Filament\Tables\PhoneColumn;
use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Geo\LaunchZones;
use App\Support\DhakaTime;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class KitchensTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                // On a phone only the first columns fit: name and status first (QA report).
                TextColumn::make('display_name')->label('রান্নাঘর')->searchable()->weight('semibold')
                    ->description(fn ($record) => $record->area?->name, position: 'below'),
                TextColumn::make('status')->label('অবস্থা')->badge(),
                PhoneColumn::make('user.phone'),
                TextColumn::make('area.name')->label('এলাকা')->placeholder('—')->visibleFrom('md'),
                TextColumn::make('daily_plates')->label('দিনে প্লেট')->placeholder('—')->sortable(),
                TextColumn::make('pending_contact_phone')
                    ->label('নতুন নম্বর')
                    ->badge()
                    ->color('warning')
                    ->formatStateUsing(fn ($state, $record) => "{$record->pending_contact_name}: {$state}".
                        ($record->pending_contact_method === 'otp' ? ' (কোডের অপেক্ষায়)' : ' (অনুমোদন দরকার)'))
                    ->placeholder('—')
                    ->toggleable(),
                IconColumn::make('location')
                    ->label('লোকেশন')
                    ->state(fn ($record) => $record->location !== null)
                    ->boolean(),
                // F55: one cook, one regular customer; more than one is from before the rule.
                TextColumn::make('pairings_count')->label('নিয়মিত গ্রাহক')->counts('pairings')->sortable()
                    ->badge()
                    ->formatStateUsing(fn (int $state) => match (true) {
                        $state === 0 => 'খালি',
                        $state === 1 => '১ জন',
                        default => Order::banglaDigits($state).' জন — বেশি',
                    })
                    ->color(fn (int $state) => match (true) {
                        $state === 0 => 'success',
                        $state === 1 => 'gray',
                        default => 'danger',
                    }),
                TextColumn::make('posts_count')->label('পোস্ট')->counts('posts')->sortable(),
                TextColumn::make('rating_avg')->label('রেটিং')->sortable()
                    ->formatStateUsing(fn ($state, $record) => $record->rating_count ? '★ '.number_format((float) $state, 1).' ('.$record->rating_count.')' : '—')->placeholder('—'),
                TextColumn::make('created_at')->label('নিবন্ধন')->since()->sortable(),
                TextColumn::make('approved_at')->label('অনুমোদন')->dateTime('d M Y')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                // F63
                RemarkActions::column('user.latestRemark'),
            ])
            ->filters([
                SelectFilter::make('status')->label('অবস্থা')->options(KitchenStatus::class),
                SelectFilter::make('area')->label('এলাকা')->relationship('area', 'name'),
                // F130: the "অপারেশনের জোন" cards on the zones page open this list with a zone set.
                SelectFilter::make('zone')->label('অপারেশনের জোন')->options(LaunchZones::filterOptions())
                    ->query(fn ($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereIn('area_id', LaunchZones::areaIds((int) ltrim($data['value'], 'z')))
                        : $query),
                // F129: by plates a day, not by number of customers.
                Filter::make('regular_free')->label('নিয়মিত গ্রাহকের জন্য প্লেট খালি আছে')
                    ->query(fn ($query) => $query->where('status', KitchenStatus::Approved)
                        ->whereRaw(Kitchen::hasAnyRoomSql())),
                Filter::make('regular_over')->label('প্লেটের চেয়ে বেশি বুক (সরাতে হবে)')
                    ->query(fn ($query) => $query
                        ->whereRaw(Kitchen::overBookedSql())),
                // F124: the four counts on "চালু আছে কি" open this list with one of these ticked.
                Filter::make('joined_today')->label('আজ নিবন্ধন করেছেন')
                    ->query(fn ($query) => $query->where('created_at', '>=', DhakaTime::startOfDay())),
                Filter::make('has_pin')->label('পিন দিয়েছেন')
                    ->query(fn ($query) => $query->whereNotNull('location')),
                Filter::make('no_pin')->label('পিন দেননি')
                    ->query(fn ($query) => $query->whereNull('location')),
                Filter::make('plates_known')->label('দিনে কত প্লেট জানা')
                    ->query(fn ($query) => $query->whereNotNull('daily_plates')),
                Filter::make('contact_waiting')
                    ->label('নম্বর অনুমোদনের অপেক্ষায়')
                    ->query(fn ($query) => $query->where('pending_contact_method', 'admin')),
            ])
            ->recordActions([
                ViewAction::make(),
                RemarkActions::add(fn ($k) => $k->user),
                ActionGroup::make([
                    PostForCookActions::postFor(),
                    PostForCookActions::menus(),
                    ...KitchenModerationActions::make(),
                    EditAction::make(),
                    CloneActions::cook(), // F155
                    RemovalActions::deleteKitchen(),
                ]),
            ]);
    }
}
