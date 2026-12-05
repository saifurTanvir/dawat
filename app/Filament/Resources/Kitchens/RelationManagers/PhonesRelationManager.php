<?php

namespace App\Filament\Resources\Kitchens\RelationManagers;

use App\Filament\Support\PhoneField;
use App\Models\KitchenPhone;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** F151: the cook's other numbers — she adds them in her app's সেটিংস; the team can too. */
class PhonesRelationManager extends RelationManager
{
    protected static string $relationship = 'phones';

    protected static ?string $title = 'আরও ফোন নম্বর';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $n = $ownerRecord->phones()->count();

        return $n ? (string) $n : null;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            PhoneField::make()->dehydrateStateUsing(fn ($state) => PhoneNumber::normalize((string) $state)),
            TextInput::make('note')->label('কার নম্বর')->maxLength(60)->placeholder('যেমন: ছেলের নম্বর'),
            Checkbox::make('whatsapp')->label('এই নম্বরে WhatsApp আছে'),
            Checkbox::make('calls')->label('এই নম্বরে কল করা যায়')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('phone')->label('নম্বর')->weight('semibold'),
                TextColumn::make('note')->label('কার নম্বর')->placeholder('—'),
                IconColumn::make('whatsapp')->label('WhatsApp')->boolean(),
                IconColumn::make('calls')->label('কল')->boolean(),
            ])
            ->headerActions([
                CreateAction::make()->label('নম্বর যোগ করুন')
                    ->visible(fn () => $this->getOwnerRecord()->phones()->count() < KitchenPhone::MAX),
            ])
            ->recordActions([
                Action::make('call')->label('কল')->icon(Heroicon::OutlinedPhone)->color('success')
                    ->url(fn (KitchenPhone $p) => 'tel:+'.PhoneNumber::international($p->phone)),
                Action::make('wa')->label('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')
                    ->visible(fn (KitchenPhone $p) => $p->whatsapp)
                    ->url(fn (KitchenPhone $p) => 'https://wa.me/'.PhoneNumber::international($p->phone), shouldOpenInNewTab: true),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('আর কোনো নম্বর নেই')
            ->emptyStateDescription('গৃহিণী নিজে অ্যাপের "সেটিংস" থেকে যোগ করতে পারেন।');
    }
}
