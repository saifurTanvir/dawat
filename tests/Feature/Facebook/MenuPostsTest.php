<?php

namespace Tests\Feature\Facebook;

use App\Enums\MealSlot;
use App\Enums\PostStatus;
use App\Filament\Pages\FacebookMenuPage;
use App\Models\AppNotification;
use App\Models\Area;
use App\Models\FbMenuPost;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Facebook\MenuPosts;
use App\Services\Messenger\Graph;
use App\Support\AdminFeatures;
use App\Support\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** F193 (owner, 14 Dec): the day's menu goes to the Facebook Page — AI writes, a person sends. */
class MenuPostsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-15 10:29', 'Asia/Dhaka'));
        config(['services.messenger.page_token' => 'page-token', 'services.messenger.graph' => 'https://graph.test/v21.0', 'app.url' => 'https://dawat.cloud']);
        $this->admin = User::factory()->admin()->create();
        MenuPosts::saveSettings(['enabled' => true]); // F239 turned it off on the live site; these tests run it
        $area = Area::factory()->create(['name' => 'মধ্য বাড্ডা']);
        $kitchen = Kitchen::factory()->approved()->create(['area_id' => $area->id, 'display_name' => 'রহিমার রান্নাঘর']);
        $other = Kitchen::factory()->create(['area_id' => $area->id, 'display_name' => 'অনুমোদন হয়নি']);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $area->id, 'title' => 'ভাত, মুরগির ঝোল, ডাল', 'meal_slot' => MealSlot::Lunch, 'status' => PostStatus::Live, 'plates_left' => 4, 'published_at' => now()->subHour(), 'available_until' => now()->addHours(4)]);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $area->id, 'title' => 'খিচুড়ি', 'meal_slot' => MealSlot::Dinner, 'status' => PostStatus::Live, 'plates_left' => 3, 'published_at' => now()->subHour(), 'available_until' => now()->addHours(9)]);
        Post::factory()->create(['kitchen_id' => $other->id, 'area_id' => $area->id, 'title' => 'লুকানো', 'meal_slot' => MealSlot::Lunch, 'status' => PostStatus::Live, 'plates_left' => 4, 'published_at' => now()->subHour(), 'available_until' => now()->addHours(4)]);
        Post::factory()->create(['kitchen_id' => $kitchen->id, 'area_id' => $area->id, 'title' => 'গতকালের', 'meal_slot' => MealSlot::Lunch, 'status' => PostStatus::Live, 'plates_left' => 4, 'published_at' => now()->subDay(), 'available_until' => now()->addHours(4)]);
    }

    private function fakeAi(): void
    {
        config(['services.ai.driver' => 'anthropic', 'services.ai.anthropic_key' => 'test-key']);
        Http::fake([
            'api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'menu_intro', 'input' => ['intro' => 'আজ দুপুরে গরম ভাত আর মুরগির ঝোল — একদম বাসার মতো। #food https://x.y']]]]),
            'graph.test/*' => Http::response(['id' => '1482964881559150_999']),
        ]);
    }

    public function test_at_the_lunch_time_a_draft_is_made_with_ai_opening_and_the_team_is_told(): void
    {
        $this->fakeAi();
        $this->travelTo(Carbon::parse('2026-12-15 10:30', 'Asia/Dhaka'));

        $this->assertSame(1, app(MenuPosts::class)->tick());

        $post = FbMenuPost::sole();
        $this->assertSame('draft', $post->status);
        $this->assertTrue($post->ai_written);
        $this->assertStringStartsWith('আজ দুপুরে গরম ভাত আর মুরগির ঝোল — একদম বাসার মতো।', $post->caption);
        $this->assertStringNotContainsString('#food', $post->caption);
        $this->assertStringNotContainsString('https://x.y', $post->caption);
        $this->assertStringContainsString('• ভাত, মুরগির ঝোল, ডাল — রহিমার রান্নাঘর, মধ্য বাড্ডা — ৳', $post->caption);
        $this->assertStringContainsString('অর্ডার করুন: https://dawat.cloud', $post->caption);
        $this->assertStringContainsString(Order::banglaDigits(Contact::phone()), $post->caption);
        $this->assertStringNotContainsString('খিচুড়ি', $post->caption);
        $this->assertStringNotContainsString('লুকানো', $post->caption);
        $this->assertStringNotContainsString('গতকালের', $post->caption);
        $this->assertTrue(AppNotification::where('user_id', $this->admin->id)->exists());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.test'));

        // The same minute again makes nothing new.
        $this->assertSame(0, app(MenuPosts::class)->tick());
    }

    public function test_one_tap_sends_it_to_the_page(): void
    {
        $this->fakeAi();
        $post = app(MenuPosts::class)->draft(MealSlot::Lunch);

        $this->assertTrue(app(MenuPosts::class)->publish($post, $this->admin));

        $post->refresh();
        $this->assertSame('posted', $post->status);
        $this->assertSame('1482964881559150_999', $post->fb_post_id);
        $this->assertSame($this->admin->id, $post->posted_by);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.test/v21.0/'.Graph::PAGE_ID.'/feed'
            && $r['message'] === $post->caption && $r['link'] === 'https://dawat.cloud/' && $r['access_token'] === 'page-token');

        // A sent post is never sent twice or rewritten.
        $this->assertTrue(app(MenuPosts::class)->publish($post));
        Http::assertSentCount(2); // one AI call, one Facebook call
        $this->assertSame('posted', app(MenuPosts::class)->draft(MealSlot::Lunch, rewrite: true)->status);
    }

    public function test_without_ai_a_plain_opening_is_used_and_a_missing_permission_is_explained(): void
    {
        config(['services.ai.driver' => 'none']);
        Http::fake(['graph.test/*' => Http::response(['error' => ['message' => '(#200) The permission(s) pages_manage_posts are not available.', 'code' => 200]], 403)]);

        $post = app(MenuPosts::class)->draft(MealSlot::Dinner);
        $this->assertFalse($post->ai_written);
        $this->assertStringContainsString('আজ রাতে পাড়ার গৃহিণীদের ঘরের রান্না', $post->caption);
        $this->assertStringContainsString('• খিচুড়ি — রহিমার রান্নাঘর', $post->caption);

        $this->assertFalse(app(MenuPosts::class)->publish($post));
        $this->assertSame('failed', $post->refresh()->status);
        $this->assertStringContainsString('pages_manage_posts', $post->error);
    }

    public function test_auto_publish_sends_without_a_tap(): void
    {
        $this->fakeAi();
        MenuPosts::saveSettings(['lunch_at' => '10:30', 'dinner_at' => '17:00', 'auto_publish' => true, 'enabled' => true]);
        $this->travelTo(Carbon::parse('2026-12-15 10:30', 'Asia/Dhaka'));

        app(MenuPosts::class)->tick();

        $this->assertSame('posted', FbMenuPost::sole()->status);
    }

    public function test_no_dishes_means_no_draft_and_the_page_is_for_its_feature_only(): void
    {
        Post::query()->update(['status' => PostStatus::Hidden->value]);
        $this->assertNull(app(MenuPosts::class)->draft(MealSlot::Lunch));

        $cx = User::factory()->create();
        $cx->assignRole(Role::where('name', 'Customer Experience')->firstOrFail());
        $this->assertFalse(AdminFeatures::allows(FacebookMenuPage::class, $cx));
        $cx->givePermissionTo(AdminFeatures::PREFIX.'facebook');
        $this->assertTrue(AdminFeatures::allows(FacebookMenuPage::class, $cx->fresh()));

        $this->actingAs($this->admin)->get('/admin/facebook-menu')->assertOk()->assertSee('ফেসবুক পেজে আজকের মেনু');
    }
}
