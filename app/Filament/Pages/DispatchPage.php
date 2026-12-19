<?php

namespace App\Filament\Pages;

use App\Enums\MealSlot;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\Order;
use App\Services\Delivery\Dispatch;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * F184 (owner, 11 Dec): "রাইডার বণ্টন" — the Operation Head gives each trip of the day its
 * delivery man (or confirms the one it has). Trips not yet set come first.
 */
class DispatchPage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.dispatch';

    protected static ?string $slug = 'dispatch';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'নিয়মিত খাবার';

    protected static ?string $navigationLabel = 'রাইডার বণ্টন';

    protected static ?string $title = 'রাইডার বণ্টন';

    protected static ?int $navigationSort = 18;

    public string $day = 'today';

    public string $slot = '';

    /** @var array<string, int|string|null> trip key => chosen rider */
    public array $pick = [];

    public function date(): string
    {
        return ($this->day === 'tomorrow' ? now('Asia/Dhaka')->addDay() : now('Asia/Dhaka'))->toDateString();
    }

    public function assign(string $key): void
    {
        $rider = (int) ($this->pick[$key] ?? 0);
        try {
            $n = app(Dispatch::class)->assign(auth()->user(), $key, $rider);
            Notification::make()->title('রাইডার ঠিক হয়েছে ('.Order::banglaDigits((string) $n).'টা বক্স)')->success()->send();
            unset($this->pick[$key]);
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
        }
    }

    protected function getViewData(): array
    {
        $trips = app(Dispatch::class)->trips($this->date(), $this->slot !== '' ? MealSlot::tryFrom($this->slot) : null);
        foreach ($trips as $t) {
            $this->pick[$t['key']] ??= $t['rider_id'];
        }

        return ['trips' => $trips, 'slots' => collect(MealSlot::cases())->mapWithKeys(fn (MealSlot $s) => [$s->value => $s->label()])->all()];
    }
}
