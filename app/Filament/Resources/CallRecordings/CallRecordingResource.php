<?php

namespace App\Filament\Resources\CallRecordings;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\CallRecordings\Pages\ManageCallRecordings;
use App\Filament\Support\FeatureGate;
use App\Models\CallRecording;
use App\Models\Order;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * F200 (owner, 16 Dec): Customer Experience uploads call recordings; at night the server
 * writes them out as text (free, on-server model) for review and feedback.
 */
class CallRecordingResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = CallRecording::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMicrophone;

    protected static string|UnitEnum|null $navigationGroup = 'গ্রাহক সেবা';

    protected static ?string $navigationLabel = 'কল রেকর্ডিং';

    protected static ?string $modelLabel = 'কল রেকর্ডিং';

    protected static ?string $pluralModelLabel = 'কল রেকর্ডিং';

    protected static ?string $slug = 'call-recordings';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'uploader']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('called_at')->label('কল')->dateTime('d M, h:i A', 'Asia/Dhaka')
                    ->description(fn (CallRecording $r) => $r->seconds ? Order::banglaDigits(gmdate($r->seconds >= 3600 ? 'H:i:s' : 'i:s', $r->seconds)) : null)
                    ->placeholder('—')->sortable(),
                TextColumn::make('phone')->label('নম্বর')->placeholder('—')
                    ->description(fn (CallRecording $r) => $r->lead?->name ? 'অ্যাডের লিড: '.$r->lead->name : null)->searchable(),
                TextColumn::make('status')->label('অবস্থা')->badge()
                    ->formatStateUsing(fn ($state) => CallRecording::STATUSES[$state][0] ?? $state)
                    ->color(fn ($state) => CallRecording::STATUSES[$state][1] ?? 'gray')
                    ->description(fn (CallRecording $r) => $r->error),
                TextColumn::make('transcript')->label('কী কথা হলো')->limit(90)->wrap()->placeholder('—'),
                TextColumn::make('original_name')->label('ফাইল')->limit(30)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('uploader.name')->label('তুলেছেন')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('অবস্থা')
                    ->options(collect(CallRecording::STATUSES)->map(fn ($s) => $s[0])->all()),
            ])
            ->recordActions([
                Action::make('read')->label('পুরো লেখা')->icon(Heroicon::OutlinedDocumentText)
                    ->visible(fn (CallRecording $r) => $r->status === 'done')
                    ->modalHeading(fn (CallRecording $r) => 'কল — '.($r->phone ?? $r->original_name))
                    ->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ')
                    ->modalContent(fn (CallRecording $r) => new HtmlString('<p style="white-space:pre-wrap;line-height:1.7">'.e($r->transcript).'</p>'
                        .'<p style="opacity:.6;font-size:12px;margin-top:12px">সার্ভারের বিনা খরচের মডেলে লেখা — কিছু শব্দ ভুল হতে পারে।</p>')),
                Action::make('listen')->label('শুনুন')->icon(Heroicon::OutlinedPlay)
                    ->url(fn (CallRecording $r) => route('admin.call-recordings.audio', $r), shouldOpenInNewTab: true),
                Action::make('again')->label('আবার লিখুন')->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (CallRecording $r) => $r->status === 'failed')
                    ->action(fn (CallRecording $r) => $r->update(['status' => 'waiting', 'error' => null])),
                DeleteAction::make()->visible(fn () => auth()->user()?->isAdmin())
                    ->after(fn (CallRecording $r) => Storage::disk('local')->delete($r->path)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageCallRecordings::route('/')];
    }
}
