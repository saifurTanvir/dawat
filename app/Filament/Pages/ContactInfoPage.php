<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Support\Contact;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F192 (owner, 14 Dec): Dawat's phone, WhatsApp, email and Facebook links in one place.
 * Saving changes the website, the app, the login help and the bot at once — no deploy.
 * Admins only.
 */
class ContactInfoPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.contact-info';

    protected static ?string $slug = 'contact-info';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhone;

    protected static string|UnitEnum|null $navigationGroup = 'সেটিংস';

    protected static ?string $navigationLabel = 'যোগাযোগের তথ্য';

    protected static ?string $title = 'দাওয়াতের যোগাযোগের তথ্য';

    protected static ?int $navigationSort = 5;

    protected function getHeaderActions(): array
    {
        return [$this->editAction()];
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->label('বদলান')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalDescription('রাখলে সাথে সাথে ওয়েবসাইট, অ্যাপ, লগইনের "কোড পাইনি" হোয়াটসঅ্যাপ আর বট নতুন তথ্য দেখাবে।')
            ->fillForm(fn () => [...Contact::all(), 'whatsapp' => Contact::whatsapp() === Contact::phone() ? null : Contact::whatsapp()])
            ->schema([
                TextInput::make('phone')->label(Contact::LABELS['phone'])->tel()->required()->placeholder('01XXXXXXXXX'),
                TextInput::make('whatsapp')->label(Contact::LABELS['whatsapp'])->tel()->placeholder('খালি রাখলে ফোন নম্বরই')->helperText('আলাদা হলে লিখুন, না হলে খালি রাখুন।'),
                TextInput::make('email')->label(Contact::LABELS['email'])->email()->required(),
                TextInput::make('facebook_page_url')->label(Contact::LABELS['facebook_page_url'])->url()->placeholder('https://www.facebook.com/...'),
                TextInput::make('facebook_url')->label(Contact::LABELS['facebook_url'])->url()->placeholder('https://www.facebook.com/groups/...'),
            ])
            ->action(function (array $data) {
                $errors = Contact::save($data, auth()->user());
                if ($errors !== []) {
                    Notification::make()->title('রাখা গেল না')->body(implode("\n", $errors))->danger()->persistent()->send();
                    throw ValidationException::withMessages(['phone' => $errors[0]]);
                }
                Notification::make()->title('রাখা হয়েছে')->body('ওয়েবসাইট, অ্যাপ আর বট এখন থেকে নতুন তথ্য দেখাবে।')->success()->send();
            });
    }

    protected function getViewData(): array
    {
        $all = Contact::all();

        return ['rows' => collect(Contact::LABELS)->map(fn ($label, $k) => ['label' => $label, 'value' => $all[$k] ?: '—'])->values()->all()];
    }
}
