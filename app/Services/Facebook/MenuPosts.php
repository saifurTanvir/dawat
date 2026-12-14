<?php

namespace App\Services\Facebook;

use App\Enums\MealSlot;
use App\Enums\PostStatus;
use App\Models\AppSetting;
use App\Models\Area;
use App\Models\FbMenuPost;
use App\Models\Order;
use App\Models\Post;
use App\Models\User;
use App\Services\Ai\AssistantUnavailableException;
use App\Services\Ai\FoodAssistant;
use App\Services\Messenger\Graph;
use App\Services\Money\CustomerPrice;
use App\Services\Orders\BookingPlanner;
use App\Services\Push\Push;
use App\Support\AdminFeatures;
use App\Support\Contact;
use App\Support\DhakaTime;
use App\Support\Roles;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * F193 (owner, 14 Dec): the day's menu goes to the Facebook Page.
 *
 * At the set time for each meal the app collects that meal's dishes from today's posts,
 * asks the AI for a short opening, adds the dish list, link and phone itself, and keeps it
 * as a draft. People with "ফেসবুক পোস্ট" get a notification and send it with one tap
 * (or it goes by itself when the admin turns on "নিজে থেকে পাঠান").
 */
class MenuPosts
{
    public const KEY = 'fb_menu';

    public const SLOTS = [MealSlot::Lunch, MealSlot::Dinner];

    public const DEFAULTS = [
        'lunch_at' => '10:30',
        'dinner_at' => '17:00',
        'auto_publish' => false,
        'enabled' => true,
    ];

    public function __construct(private readonly FoodAssistant $ai) {}

    /** @return array{lunch_at: string, dinner_at: string, auto_publish: bool, enabled: bool} */
    public static function settings(): array
    {
        return [...self::DEFAULTS, ...AppSetting::get(self::KEY)];
    }

    public static function saveSettings(array $data, ?User $by = null): void
    {
        AppSetting::put(self::KEY, [
            'lunch_at' => (string) ($data['lunch_at'] ?? self::DEFAULTS['lunch_at']),
            'dinner_at' => (string) ($data['dinner_at'] ?? self::DEFAULTS['dinner_at']),
            'auto_publish' => (bool) ($data['auto_publish'] ?? false),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ], $by);
    }

    /**
     * Today's dishes of a meal, as buyers see them: no addresses, no locations.
     *
     * @return list<array{post_id: int, title: string, kitchen: string, area: ?string, price_taka: int}>
     */
    public function dishes(MealSlot $slot): array
    {
        $open = Area::postsOpenIds();

        return Post::query()
            ->with(['kitchen', 'area'])
            ->where('meal_slot', $slot->value)
            ->whereIn('status', [PostStatus::Live->value, PostStatus::SoldOut->value])
            ->where('published_at', '>=', DhakaTime::startOfDay())
            ->when($open, fn ($q, array $ids) => $q->whereIn('posts.area_id', $ids))
            ->orderBy('published_at')
            ->get()
            ->filter(fn (Post $p) => $p->kitchen?->isApproved() && ($p->plates_left + $p->held_plates) > 0)
            ->unique(fn (Post $p) => mb_strtolower(trim($p->title)).'|'.$p->kitchen_id)
            ->map(fn (Post $p) => [
                'post_id' => $p->id,
                'title' => trim($p->title),
                'kitchen' => (string) $p->kitchen->display_name,
                'area' => $p->area?->name,
                'price_taka' => (int) round(CustomerPrice::post($p) / 100),
            ])
            ->values()
            ->all();
    }

    /** The draft for a meal today — new or refreshed. Null when no dish is posted for it yet. */
    public function draft(MealSlot $slot, bool $rewrite = false): ?FbMenuPost
    {
        $today = BookingPlanner::today();
        $existing = FbMenuPost::whereDate('service_date', $today)->where('meal_slot', $slot->value)->first();
        if ($existing && $existing->status === 'posted') {
            return $existing;
        }
        $dishes = $this->dishes($slot);
        if ($dishes === []) {
            return $existing;
        }
        if ($existing && ! $rewrite && $existing->dishes == $dishes) {
            return $existing;
        }
        [$caption, $ai] = $this->caption($slot, $dishes);

        return FbMenuPost::updateOrCreate(
            ['service_date' => $today, 'meal_slot' => $slot->value],
            ['status' => 'draft', 'caption' => $caption, 'dishes' => $dishes, 'ai_written' => $ai, 'error' => null],
        );
    }

    /** @return array{0: string, 1: bool} the caption, and whether the AI wrote the opening */
    public function caption(MealSlot $slot, array $dishes): array
    {
        $ai = false;
        $intro = 'আজ '.$slot->label().'ে পাড়ার গৃহিণীদের ঘরের রান্না — হোটেলের তেল-মসলা নয়, পরিবারের জন্য যেভাবে রাঁধেন সেভাবেই। 🍛';
        if ($this->ai->available()) {
            try {
                $intro = $this->ai->menuIntro($slot->food(), array_column($dishes, 'title'));
                $ai = true;
            } catch (AssistantUnavailableException $e) {
                Log::info('fb menu intro fell back', ['why' => $e->getMessage()]);
            }
        }

        $lines = collect($dishes)->map(fn (array $d) => '• '.$d['title'].' — '.$d['kitchen'].($d['area'] ? ', '.$d['area'] : '').' — ৳'.Order::banglaDigits((string) $d['price_taka']));
        $tail = [
            'অর্ডার করুন: '.rtrim(config('app.url'), '/'),
            'ফোন/হোয়াটসঅ্যাপ: '.Order::banglaDigits(Contact::phone()).(Contact::whatsapp() !== Contact::phone() ? ' / '.Order::banglaDigits(Contact::whatsapp()) : ''),
            'টাকা দেবেন খাবার হাতে পেয়ে।',
            '#দাওয়াত #ঘরের_খাবার #ঢাকা',
        ];

        return [trim($intro)."\n\n".$lines->implode("\n")."\n\n".implode("\n", $tail), $ai];
    }

    /** Sends a draft to the Page. True when Facebook took it. */
    public function publish(FbMenuPost $post, ?User $by = null): bool
    {
        if ($post->status === 'posted') {
            return true;
        }
        $token = Graph::pageToken();
        if ($token === '') {
            return $this->fail($post, 'পেজের টোকেন নেই। মেসেঞ্জার পাতায় পেজ যুক্ত করুন।');
        }
        try {
            $res = Http::timeout(20)->asForm()->post(config('services.messenger.graph').'/'.Graph::PAGE_ID.'/feed', [
                'message' => $post->caption,
                'link' => rtrim(config('app.url'), '/').'/',
                'access_token' => $token,
            ]);
        } catch (ConnectionException) {
            return $this->fail($post, 'Facebook-এর সার্ভারে পৌঁছানো যায়নি। একটু পরে আবার চাপুন।');
        }
        if ($res->failed() || ! $res->json('id')) {
            $code = (int) $res->json('error.code');
            $why = in_array($code, [10, 200, 3, 190], true) || str_contains((string) $res->json('error.message'), 'permission')
                ? 'পেজের টোকেনে পোস্ট করার অনুমতি নেই। মেসেঞ্জার পাতায় নতুন টোকেন দিন — Graph Explorer-এ pages_manage_posts আর pages_read_engagement টিক দিয়ে।'
                : 'Facebook: '.mb_substr((string) ($res->json('error.message') ?: 'error '.$res->status()), 0, 200);

            return $this->fail($post, $why);
        }

        $post->forceFill(['status' => 'posted', 'fb_post_id' => (string) $res->json('id'), 'error' => null, 'posted_by' => $by?->id, 'posted_at' => now()])->save();

        return true;
    }

    public function skip(FbMenuPost $post): void
    {
        if ($post->status !== 'posted') {
            $post->forceFill(['status' => 'skipped'])->save();
        }
    }

    /** Every minute: at each meal's time, make the draft and tell the team (or send it). */
    public function tick(): int
    {
        $s = self::settings();
        if (! $s['enabled']) {
            return 0;
        }
        $now = now(DhakaTime::TZ)->format('H:i');
        $done = 0;
        foreach (self::SLOTS as $slot) {
            if (($s[$slot->value.'_at'] ?? null) !== $now) {
                continue;
            }
            if (FbMenuPost::whereDate('service_date', BookingPlanner::today())->where('meal_slot', $slot->value)->exists()) {
                continue; // already made (by hand or a minute ago)
            }
            $post = $this->draft($slot);
            if (! $post || $post->status !== 'draft') {
                continue;
            }
            $done++;
            if ($s['auto_publish']) {
                $ok = $this->publish($post);
                if (! $ok) {
                    self::tell('ফেসবুকে মেনু যায়নি', 'আজ '.$slot->label().'ের পোস্ট: '.$post->error, 'fb-menu-'.$post->id);
                }
            } else {
                self::tell('আজ '.$slot->label().'ের মেনু পোস্ট তৈরি', count($post->dishes).'টা খাবার — দেখে এক চাপে ফেসবুক পেজে পাঠান।', 'fb-menu-'.$post->id);
            }
        }

        return $done;
    }

    /** Who hears of drafts: people given "ফেসবুক পোস্ট", else the admins. */
    public static function team(): Collection
    {
        $ids = User::permission(AdminFeatures::PREFIX.'facebook')->pluck('id');

        return $ids->merge(User::role(Roles::ADMIN)->pluck('id'))->unique()->values();
    }

    private static function tell(string $title, string $body, string $tag): void
    {
        self::team()->each(fn ($id) => Push::toUser($id, $title, $body, '/admin/facebook-menu', $tag));
    }

    private function fail(FbMenuPost $post, string $why): bool
    {
        $post->forceFill(['status' => 'failed', 'error' => mb_substr($why, 0, 300)])->save();

        return false;
    }
}
