<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Post;
use App\Services\Kitchens\CookDay;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Owner, 3 Dec: proof on the home page — food our cooks really sent in the
 * last days: the photo she took, the dish, and what the customer finally
 * paid for a plate (her price plus delivery). Only posts with a photo and at
 * least one box delivered; nothing about where she lives.
 */
class CookedLatelyController extends Controller
{
    public const DAYS = 14;

    public const MAX = 12;

    /** GET /api/v1/cooked-lately */
    public function index(): JsonResponse
    {
        $items = Cache::remember('cooked-lately', 600, function () {
            $orders = Order::where('status', OrderStatus::Delivered)
                ->where('delivered_at', '>=', now()->subDays(self::DAYS))
                ->whereNotNull('post_id')
                ->whereHas('post.images')
                ->latest('delivered_at')
                ->limit(300)
                ->get(['id', 'post_id', 'food_paisa', 'delivery_fee_paisa', 'receiver_paisa', 'offer_paisa', 'plates', 'service_date', 'delivered_at']);

            $posts = Post::whereIn('id', $orders->pluck('post_id')->unique())
                ->with(['images' => fn ($q) => $q->orderBy('sort_order'), 'kitchen.area'])->get()->keyBy('id');

            return $orders->groupBy('post_id')
                ->map(function (Collection $boxes, int $postId) use ($posts) {
                    $post = $posts[$postId] ?? null;
                    $image = $post?->images->first();
                    if (! $post || ! $image) {
                        return null;
                    }
                    $box = $boxes->first();
                    $date = Carbon::parse($box->service_date)->toDateString();

                    return [
                        'id' => $post->id,
                        'title' => $post->title,
                        'image' => $image->url(),
                        'cook' => $post->kitchen?->display_name,
                        'area' => $post->kitchen?->area?->name,
                        'meal' => $post->meal_slot?->label(),
                        'day' => $this->dayText($date),
                        // What a customer finally paid for one plate: her price and the delivery.
                        'paid_paisa' => intdiv((int) $box->food_paisa + (int) $box->delivery_fee_paisa + (int) $box->offer_paisa, max(1, (int) $box->plates)),
                        'at' => $box->delivered_at?->toIso8601String(),
                    ];
                })
                ->filter()->sortByDesc('at')->take(self::MAX)->values()->all();
        });

        return response()->json(['data' => $items]);
    }

    private function dayText(string $date): string
    {
        $today = now('Asia/Dhaka')->toDateString();

        return match ($date) {
            $today => 'আজ',
            now('Asia/Dhaka')->subDay()->toDateString() => 'গতকাল',
            default => CookDay::dayName($date),
        };
    }
}
