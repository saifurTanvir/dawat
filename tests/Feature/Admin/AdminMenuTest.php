<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\AreaManagerBoxesPage;
use App\Filament\Pages\Money;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\User;
use App\Support\AdminMenu;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner (19 Dec): the admin menu in eight groups, each menu saying what it is for. */
class AdminMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_menu_is_in_one_of_the_eight_groups_with_a_line(): void
    {
        $panel = Filament::getPanel('admin');
        $menus = collect([...$panel->getPages(), ...$panel->getResources()])
            ->filter(fn (string $c) => $c::shouldRegisterNavigation())->values();

        foreach ($menus as $c) {
            $this->assertArrayHasKey($c, AdminMenu::items(), "$c has no place in App\\Support\\AdminMenu");
            if (filled($c::getCluster())) { // a tab of one menu (owner, 22 Dec): the menu has the group
                $this->assertArrayHasKey($c::getCluster(), AdminMenu::items(), $c);
                $this->assertNull($c::getNavigationGroup(), $c);
            } else {
                $this->assertArrayHasKey($c::getNavigationGroup(), AdminMenu::GROUPS, $c);
            }
            $this->assertNotEmpty(AdminMenu::about($c));
        }
        $this->assertSame('অ্যাকাউন্টস', Money::getNavigationGroup());
        $this->assertSame('সব বক্স (অর্ডার)', OrderResource::getNavigationLabel());
        $this->assertSame('এলাকা ম্যানেজারের বক্স', AreaManagerBoxesPage::getNavigationLabel());
        $this->assertSame('/admin/taka/money', parse_url(Money::getUrl(), PHP_URL_PATH)); // URLs stay
    }

    public function test_the_menu_shows_what_each_page_is_for(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin/orders')->assertOk()
            ->assertSee('অ্যাকাউন্টস')->assertSee('আজকের কাজ')
            ->assertSee('প্রতিটা বক্স: কার, কোন বেলা, দাম, এখন কোথায়', false)   // under the title
            ->assertSee('dw-tip', false);                                          // the hover box
        $this->get('/admin/taka/cash-box')->assertOk()->assertSee('দাওয়াতের হাতে নগদ আর বিকাশে কত আছে');
    }
}
