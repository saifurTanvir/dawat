<?php

namespace App\Filament\Resources\BotFactChanges;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\BotFactChanges\Pages\ManageBotFactChanges;
use App\Filament\Support\FeatureGate;
use App\Models\BotFact;
use App\Models\BotFactChange;
use App\Services\Bot\BotFactChanges;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F183: requests to change "বটের জ্ঞান" from staff. Admins approve or reject; staff
 * see their own requests and what happened to them.
 */
class BotFactChangeResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = BotFactChange::class;

    protected static ?string $slug = 'bot-fact-changes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|UnitEnum|null $navigationGroup = 'রাঁধুনি ও খাবার';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'বটের জ্ঞানে বদলের অনুরোধ';

    protected static ?string $pluralModelLabel = 'বটের জ্ঞানে অনুমোদন';

    public static function getNavigationBadge(): ?string
    {
        $n = static::getEloquentQuery()->pending()->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['requester', 'reviewer']);
        $user = auth()->user();

        return $user?->isAdmin() ? $query : $query->where('requested_by', $user?->id ?? 0);
    }

    public static function table(Table $table): Table
    {
        $admin = fn () => (bool) auth()->user()?->isAdmin();

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('status')->label('অবস্থা')->badge()
                    ->formatStateUsing(fn (string $state) => BotFactChange::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'pending' => 'warning', 'approved' => 'success', default => 'danger'
                    }),
                TextColumn::make('action')->label('কী')->badge()->color('gray')
                    ->formatStateUsing(fn (string $state) => BotFactChange::ACTIONS[$state] ?? $state),
                TextColumn::make('data.topic')->label('বিষয়')->weight('semibold')->wrap(),
                TextColumn::make('data.body')->label('নতুন লেখা')->wrap()->limit(220),
                TextColumn::make('before.body')->label('আগের লেখা')->wrap()->limit(220)->placeholder('—')->color('gray'),
                TextColumn::make('details')->label('অন্য বদল')->wrap()->state(fn (BotFactChange $r) => self::otherChanges($r))->placeholder('—'),
                TextColumn::make('requester.name')->label('কে চাইলেন'),
                TextColumn::make('created_at')->label('কখন')->since(),
                TextColumn::make('review')->label('অ্যাডমিন')->wrap()->placeholder('—')
                    ->state(fn (BotFactChange $r) => $r->reviewer ? trim($r->reviewer->name.($r->review_note ? ': '.$r->review_note : '')) : null),
            ])
            ->filters([
                SelectFilter::make('status')->label('অবস্থা')->options(BotFactChange::STATUSES)->default('pending'),
            ])
            ->recordActions([
                Action::make('approve')->label('অনুমোদন দিন')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (BotFactChange $r) => $admin() && $r->isPending())
                    ->requiresConfirmation()
                    ->modalDescription('অনুমোদন দিলেই বট এখন থেকে নতুন লেখাটা বলবে।')
                    ->action(fn (BotFactChange $record) => self::run(fn () => BotFactChanges::approve($record, auth()->user()), 'চালু হয়েছে — বট এখন নতুন লেখা বলবে।')),
                Action::make('reject')->label('বাতিল')->icon(Heroicon::OutlinedXMark)->color('danger')
                    ->visible(fn (BotFactChange $r) => $admin() && $r->isPending())
                    ->schema([Textarea::make('note')->label('কেন (যিনি চেয়েছেন তিনি দেখবেন)')->rows(2)->maxLength(255)])
                    ->action(fn (BotFactChange $record, array $data) => self::run(fn () => BotFactChanges::reject($record, auth()->user(), $data['note'] ?? null), 'বাতিল করা হয়েছে।')),
            ]);
    }

    private static function run(callable $do, string $ok): void
    {
        try {
            $do();
            Notification::make()->title($ok)->success()->send();
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
        }
    }

    /** Audience, on/off and feature changes, in a line. */
    private static function otherChanges(BotFactChange $r): ?string
    {
        $new = $r->data ?? [];
        $old = $r->before ?? [];
        $parts = [];
        if (($new['audience'] ?? null) !== ($old['audience'] ?? null)) {
            $parts[] = 'কার জন্য: '.(BotFact::AUDIENCES[$new['audience'] ?? 'all'] ?? '');
        }
        if (array_key_exists('is_active', $new) && (bool) $new['is_active'] !== (bool) ($old['is_active'] ?? true)) {
            $parts[] = $new['is_active'] ? 'চালু হবে' : 'বন্ধ হবে';
        }
        if (($new['feature'] ?? null) !== ($old['feature'] ?? null) && filled($new['feature'] ?? null)) {
            $parts[] = 'ফিচার: '.$new['feature'];
        }

        return $parts ? implode(' · ', $parts) : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBotFactChanges::route('/'),
        ];
    }
}
