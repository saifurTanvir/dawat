<?php

namespace Tests\Support;

use App\Enums\MealSlot;
use App\Models\CookMenu;
use App\Models\Kitchen;
use App\Models\Post;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * F162: today's meal is the menu sent the evening before (by 9pm) and posted in the
 * morning. Tests that only need today's post and boxes go through both steps here.
 */
trait MenuTheNightBefore
{
    /** @param  list<UploadedFile>  $images */
    protected function menuToday(Kitchen $kitchen, string $slot, string $text, int $priceTaka, int $extra = 0, array $images = [], ?User $by = null): Post
    {
        $now = Carbon::now('Asia/Dhaka');
        $this->travelTo($now->copy()->subDay()->setTime(20, 0));
        $menu = app(CookDay::class)->sendMenu($kitchen->fresh(), MealSlot::from($slot), $text, $priceTaka * 100, $images, $by ?? $kitchen->user, $extra);
        $this->travelTo($now);

        return app(CookDay::class)->publishMenu(CookMenu::findOrFail($menu->id));
    }
}
