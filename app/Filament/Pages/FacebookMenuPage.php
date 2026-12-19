<?php

namespace App\Filament\Pages;

use App\Enums\MealSlot;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\FbMenuPost;
use App\Services\Facebook\MenuPosts;
use App\Support\ContactHours;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * F193 (owner, 14 Dec): today's menu posts for the Facebook Page.
 * The app writes them (AI opening + the dish list); a person reads and sends with one tap.
 */
class FacebookMenuPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.facebook-menu';

    protected static ?string $slug = 'facebook-menu';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'প্রধান';

    protected static ?string $navigationLabel = 'ফেসবুক মেনু পোস্ট';

    protected static ?string $title = 'ফেসবুক পেজে আজকের মেনু';

    public static function getNavigationBadge(): ?string
    {
        $n = FbMenuPost::whereDate('service_date', now('Asia/Dhaka')->toDateString())->where('status', 'draft')->count();

        return $n > 0 ? (string) $n : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->makeAction(MealSlot::Lunch),
            $this->makeAction(MealSlot::Dinner),
            $this->settingsAction(),
        ];
    }

    private function makeAction(MealSlot $slot): Action
    {
        return Action::make('make_'.$slot->value)
            ->label($slot->label().'ের পোস্ট বানান')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->action(function (MenuPosts $posts) use ($slot) {
                $post = $posts->draft($slot, rewrite: true);
                if (! $post) {
                    Notification::make()->title('আজ '.$slot->of().' কোনো খাবার এখনো পোস্ট হয়নি')->warning()->send();

                    return;
                }
                Notification::make()->title($post->status === 'posted' ? 'এটা আগেই পেজে গেছে' : 'পোস্ট তৈরি — দেখে পাঠান')->success()->send();
            });
    }

    public function settingsAction(): Action
    {
        $times = [];
        for ($m = 6 * 60; $m < 23 * 60; $m += 15) {
            $hm = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            $times[$hm] = ContactHours::clock($hm);
        }

        return Action::make('settings')
            ->label('সময় ও নিয়ম')
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->color('gray')
            ->fillForm(fn () => MenuPosts::settings())
            ->schema([
                Toggle::make('enabled')->label('প্রতিদিন নিজে থেকে পোস্ট তৈরি হবে'),
                Select::make('lunch_at')->label('দুপুরের পোস্ট তৈরির সময়')->options($times)->searchable()->required(),
                Select::make('dinner_at')->label('রাতের পোস্ট তৈরির সময়')->options($times)->searchable()->required(),
                Toggle::make('auto_publish')->label('কেউ না চাপলেও নিজে থেকে পেজে পাঠান')
                    ->helperText('বন্ধ থাকলে তৈরি হয়ে নোটিফিকেশন যায়, আপনি দেখে এক চাপে পাঠান।'),
            ])
            ->action(function (array $data) {
                MenuPosts::saveSettings($data, auth()->user());
                Notification::make()->title('রাখা হয়েছে')->success()->send();
            });
    }

    public function publishAction(): Action
    {
        return Action::make('publish')
            ->label('ফেসবুকে পাঠান')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->requiresConfirmation()
            ->modalHeading('দাওয়াত পেজে এখনই পোস্ট হবে')
            ->modalDescription('পাঠানোর পর পেজের সবাই দেখবেন।')
            ->action(function (array $arguments, MenuPosts $posts) {
                $post = FbMenuPost::findOrFail($arguments['post']);
                if ($posts->publish($post, auth()->user())) {
                    Notification::make()->title('ফেসবুক পেজে গেছে')->success()->send();
                } else {
                    Notification::make()->title('যায়নি')->body($post->error)->danger()->persistent()->send();
                }
            });
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->label('লেখা বদলান')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->fillForm(fn (array $arguments) => ['caption' => FbMenuPost::find($arguments['post'])?->caption])
            ->schema([Textarea::make('caption')->label('পোস্টের লেখা')->rows(14)->required()->maxLength(5000)])
            ->action(function (array $arguments, array $data) {
                $post = FbMenuPost::findOrFail($arguments['post']);
                if ($post->status !== 'posted') {
                    $post->forceFill(['caption' => trim($data['caption']), 'status' => 'draft', 'error' => null])->save();
                }
            });
    }

    public function rewriteAction(): Action
    {
        return Action::make('rewrite')
            ->label('AI দিয়ে আবার লিখুন')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->action(function (array $arguments, MenuPosts $posts) {
                $post = FbMenuPost::findOrFail($arguments['post']);
                $posts->draft($post->meal_slot, rewrite: true);
            });
    }

    public function skipAction(): Action
    {
        return Action::make('skip')
            ->label('আজ পাঠাব না')
            ->color('gray')
            ->requiresConfirmation()
            ->action(function (array $arguments, MenuPosts $posts) {
                $posts->skip(FbMenuPost::findOrFail($arguments['post']));
            });
    }

    protected function getViewData(): array
    {
        $s = MenuPosts::settings();

        return [
            'today' => FbMenuPost::whereDate('service_date', now('Asia/Dhaka')->toDateString())->orderBy('meal_slot')->get(),
            'recent' => FbMenuPost::with('postedBy')->whereDate('service_date', '<', now('Asia/Dhaka')->toDateString())->latest('service_date')->limit(14)->get(),
            'settings' => $s,
            'lunchAt' => ContactHours::clock($s['lunch_at']),
            'dinnerAt' => ContactHours::clock($s['dinner_at']),
        ];
    }
}
