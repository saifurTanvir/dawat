<?php

namespace App\Http\Controllers\Web;

use App\Enums\PostStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Post;
use App\Services\Money\CustomerPrice;
use App\Support\Seo;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Serves the Vue app. For /p/{id} it adds Open Graph tags, so a link sent on
 * WhatsApp or Facebook previews with the share card (F19). F31: the home page
 * carries readable text and schema.org data, private screens are noindex,
 * and paths the app does not know answer 404.
 */
class SpaController extends Controller
{
    /** Screens behind a login or a QR code: useful to people, not to search. */
    private const PRIVATE = ['login', 'cook', 'cook/today', 'cook/money', 'cook/paid', 'cook/price', 'cook/settings', 'cook/join', 'cook/setup', 'cook/new', 'cook/posts', 'cook/sales', 'cook/prices', 'history', 'regular', 'regular/money', 'regular/paid', 'regular/settings', 'regular/join', 'orders', 'shahidar', 'shahidar/boxes', 'shahidar/cash', 'shahidar/income', 'shahidar/people', 'shahidar/map', 'shahidar/all', 'notifications', 'account'];

    /** Same screens with an id or code in the path (keep in step with resources/js/router.js). */
    private const PRIVATE_PATTERN = '#^(q|s|l|as)/[^/]+$|^shahidar/kitchens/\d+$|^shahidar/(round|return|box-round)/\d+$|^n/\d+$#';

    /** The area-manager job page and its older link: public, so ads and link previews can open it. */
    private const JOIN = ['join/area-manager', 'join/shahidar'];

    public function __invoke(Request $request): Response
    {
        $path = trim($request->path(), '/');

        if ($path === '') {
            $areas = Seo::areas();

            return response()->view('spa', [
                'meta' => Seo::meta(
                    // F191 (owner, 14 Dec): "Dawat" first, and the words people search for — ঘরের খাবার, ভালো ও স্বাস্থ্যকর খাবার.
                    'Dawat দাওয়াত — ঢাকায় ঘরের খাবার, স্বাস্থ্যকর দুপুরের লাঞ্চ | dawat.cloud',
                    'Dawat (দাওয়াত): '.Seo::of(config('dawat.seo.region')).' গৃহিণীদের বাসায় রান্না ভালো, পরিষ্কার, স্বাস্থ্যকর ঘরের খাবার — হোটেলের বাড়তি তেল-মসলা নয়। আজকের রান্না দেখে অর্ডার করুন, বা অফিসে প্রতিদিনের লাঞ্চ নিন। Homemade, healthy food in Dhaka.',
                    '/',
                ),
                'jsonLd' => Seo::jsonLd(Seo::siteGraph()),
                'intro' => true,
                'areas' => $areas,
            ]);
        }

        if ($path === 'app') {
            return response()->view('spa', ['meta' => Seo::meta(
                'দাওয়াত অ্যাপ ইনস্টল করুন — পাড়ার ঘরের খাবার',
                'দাওয়াত অ্যাপ ফোনের হোম স্ক্রিনে রাখুন। Play Store লাগে না, এক চাপে খুলবে।',
                '/app',
            )]);
        }

        if (in_array($path, self::JOIN, true)) {
            return response()->view('spa', ['meta' => Seo::meta(
                'এলাকা ম্যানেজার হিসেবে যোগ দিন — দাওয়াত',
                'নিজের পাড়ায় গৃহিণীদের রান্না করা খাবার অফিস আর বাসায় পৌঁছে দিন। দাওয়াতে এলাকা ম্যানেজারের কাজের আবেদন করুন।',
                '/join/area-manager',
            )]);
        }

        if (in_array($path, self::PRIVATE, true) || preg_match(self::PRIVATE_PATTERN, $path)) {
            return response()->view('spa', ['meta' => $this->defaults('noindex,nofollow')]);
        }

        // Vue shows its "not found" screen; search engines get a real 404.
        return response()->view('spa', ['meta' => $this->defaults('noindex,follow')], 404);
    }

    public function post(string $id): Response
    {
        $post = ctype_digit($id) ? Post::with(['kitchen', 'area', 'images'])->find($id) : null;

        if (! $post || $post->status === PostStatus::Hidden || ! $post->kitchen->isApproved()) {
            return response()->view('spa', ['meta' => $this->defaults('noindex,follow')], 404);
        }

        $price = '৳'.Order::banglaDigits((string) round(CustomerPrice::post($post) / 100));
        // A post lives for one meal; afterwards it stays reachable but leaves the index.
        $live = Post::visibleNow()->whereKey($post->id)->exists();

        return response()->view('spa', ['meta' => Seo::meta(
            "{$post->title} · {$price} — {$post->kitchen->display_name}",
            Str::limit(collect([
                $post->area ? Seo::in($post->area->name).' ঘরের রান্না' : 'ঘরের রান্না',
                $post->note,
            ])->filter()->implode('। '), 180),
            '/p/'.$post->id,
            $live ? 'index,follow' : 'noindex,follow',
            $post->shareImageUrl() ?? $post->images->first()?->url(),
        )]);
    }

    /** @return array<string, string|null> */
    private function defaults(string $robots): array
    {
        return [
            ...Seo::meta(Seo::SITE_NAME.' — পাড়ার ঘরের খাবার', 'আশেপাশের গৃহিণীদের আজকের রান্না, কাছেরটা আগে।', null, $robots),
            'canonical' => null,
        ];
    }
}
