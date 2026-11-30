<?php

namespace Tests\Feature\Post;

use App\Enums\PostStatus;
use App\Filament\Resources\Kitchens\Pages\EditKitchen;
use App\Models\Kitchen;
use App\Models\Post;
use App\Models\User;
use App\Services\Posts\PostForCook;
use Database\Seeders\TagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\JpegWithExif;
use Tests\TestCase;

/** F125 (owner, 30 Nov): one meal from a cook per meal of the day, unless the admin allows more. */
class OneMealPerSlotTest extends TestCase
{
    use RefreshDatabase;

    private Kitchen $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
        $this->seed(TagSeeder::class);
        $this->kitchen = Kitchen::factory()->approved()->at(23.8069, 90.3654)->create();
        $this->travelTo(now('Asia/Dhaka')->setTime(10, 0));
    }

    private function publish(string $slot = 'lunch')
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, JpegWithExif::make(400, 300, 1));

        return $this->actingAs($this->kitchen->user, 'sanctum')->post('/api/v1/posts', [
            'images' => [new UploadedFile($path, 'bhat.jpg', 'image/jpeg', null, true)],
            'title' => 'ভাত, ডাল', 'price_taka' => 120, 'plates_total' => 2,
            'meal_slot' => $slot, 'available_hours' => 3,
        ], ['Accept' => 'application/json']);
    }

    public function test_one_post_per_meal_a_day_and_other_meals_stay_open(): void
    {
        $this->publish('lunch')->assertCreated();

        $this->publish('lunch')->assertUnprocessable()
            ->assertJsonPath('errors.meal_slot.0', 'আজ দুপুরের খাবার পোস্ট করা হয়ে গেছে। এক বেলায় একটাই খাবার নেওয়া হয় — আরেক বেলার জন্য পোস্ট দিতে পারেন।');

        $this->publish('dinner')->assertCreated();
        $this->publish('breakfast')->assertCreated();
        $this->assertSame(3, Post::count());

        $this->actingAs($this->kitchen->user, 'sanctum')->getJson('/api/v1/my/bookings')->assertOk()
            ->assertJsonPath('data.full_slots', ['breakfast', 'lunch', 'dinner'])
            ->assertJsonPath('data.posts_per_slot', 1);

        // Next day it starts again.
        $this->travel(1)->days();
        $this->publish('lunch')->assertCreated();
    }

    public function test_a_post_the_team_hid_does_not_count(): void
    {
        $this->publish('lunch')->assertCreated();
        Post::first()->update(['status' => PostStatus::Hidden]);

        $this->publish('lunch')->assertCreated();
    }

    public function test_sold_out_or_expired_posts_still_count(): void
    {
        $this->publish('lunch')->assertCreated();
        Post::first()->update(['status' => PostStatus::SoldOut]);

        $this->publish('lunch')->assertUnprocessable();
    }

    public function test_the_area_manager_and_the_team_are_held_to_it_too(): void
    {
        $this->publish('lunch')->assertCreated();

        try {
            app(PostForCook::class)->post($this->kitchen, ['title' => 'খিচুড়ি', 'price_taka' => 100, 'plates_total' => 2, 'meal_slot' => 'lunch', 'available_hours' => 2], [], 'shahidar', User::factory()->create());
            $this->fail('second lunch post went through');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('এক বেলায় একটাই খাবার', $e->errors()['meal_slot'][0]);
        }
        $this->assertSame(1, Post::count());
    }

    public function test_admin_can_allow_one_cook_more(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(EditKitchen::class, ['record' => $this->kitchen->id])
            ->fillForm(['max_posts_per_slot' => 2])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(2, $this->kitchen->fresh()->postsPerSlot());
        $this->kitchen->refresh();

        $this->publish('lunch')->assertCreated();
        $this->publish('lunch')->assertCreated();
        $this->publish('lunch')->assertUnprocessable()
            ->assertJsonPath('errors.meal_slot.0', 'আজ দুপুরের ২টা খাবার পোস্ট করা হয়ে গেছে, এর বেশি নেওয়া হয় না। আরেক বেলার জন্য পোস্ট দিতে পারেন।');

        // Another cook keeps the default.
        $this->assertSame(1, Kitchen::factory()->approved()->create()->postsPerSlot());
    }
}
