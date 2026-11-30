<?php

namespace Tests\Feature\Post;

use App\Models\Area;
use App\Models\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F119: posts only where area managers work (Badda for now). */
class PostsOpenAreasTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyers_see_only_posts_from_open_areas(): void
    {
        $open = Post::factory()->create();
        $closed = Post::factory()->create();
        Area::whereKey($open->area_id)->update(['posts_open' => true]);

        $ids = Post::query()->visibleNow()->pluck('id')->all();

        $this->assertContains($open->id, $ids);
        $this->assertNotContains($closed->id, $ids);
    }

    public function test_no_area_ticked_means_no_limit(): void
    {
        $a = Post::factory()->create();
        $b = Post::factory()->create();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], Post::query()->visibleNow()->pluck('id')->all());
    }

    public function test_a_cook_outside_open_areas_cannot_post_and_is_told_why(): void
    {
        $post = Post::factory()->create();
        $kitchen = $post->kitchen;
        $other = Area::factory()->create(['posts_open' => true]);
        $this->assertNotSame($other->id, $kitchen->area_id);

        $this->actingAs($kitchen->user, 'sanctum')
            ->getJson('/api/v1/kitchen')
            ->assertJsonPath('data.posts_open', false)
            ->assertJsonPath('data.posts_closed_message', Area::POSTS_CLOSED);

        $this->actingAs($kitchen->user, 'sanctum')
            ->postJson('/api/v1/posts', ['title' => 'ভাত'])
            ->assertStatus(422)
            ->assertJsonPath('message', Area::POSTS_CLOSED);
    }

    public function test_a_cook_in_an_open_area_sees_the_post_button(): void
    {
        $post = Post::factory()->create();
        Area::whereKey($post->kitchen->area_id)->update(['posts_open' => true]);

        $this->actingAs($post->kitchen->user, 'sanctum')
            ->getJson('/api/v1/kitchen')
            ->assertJsonPath('data.posts_open', true)
            ->assertJsonPath('data.posts_closed_message', null);
    }
}
