<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * F145: one meal on the cooks' price guide — what it might sell for. Cooks see
 * it from "কোন খাবারের সম্ভাব্য দাম কত রাখবেন"; the bot gets the same list.
 */
#[Fillable(['title', 'price_paisa', 'sort_order', 'is_active'])]
class PriceGuide extends Model
{
    public const BOT_TOPIC = 'কোন খাবারের সম্ভাব্য দাম কত';

    protected function casts(): array
    {
        return ['price_paisa' => 'integer', 'sort_order' => 'integer', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::syncBotFact());
        static::deleted(fn () => static::syncBotFact());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('price_paisa')->orderBy('sort_order')->orderBy('id');
    }

    /** Keeps the bot's row in step with the list, so the bot tells cooks the same prices. */
    public static function syncBotFact(): void
    {
        $items = static::query()->active()->get();
        $fact = BotFact::firstOrNew(['audience' => 'cook', 'topic' => self::BOT_TOPIC]);

        if ($items->isEmpty()) {
            if ($fact->exists) {
                $fact->update(['is_active' => false]);
            }

            return;
        }

        $lines = $items->groupBy('price_paisa')
            ->map(fn ($group, $paisa) => Order::banglaDigits((string) intdiv((int) $paisa, 100)).' টাকা: '.$group->pluck('title')->implode('; '))
            ->implode('। ');

        $fact->fill([
            'feature' => 'F145',
            'is_active' => true,
            'sort_order' => $fact->sort_order ?? 500,
            'body' => 'গৃহিণী কোন খাবারের দাম কত রাখবেন জানতে চাইলে এই তালিকা থেকে বলবেন (এটা গৃহিণীর লেখা প্লেটপ্রতি দাম, শুধু ধারণা দেওয়ার জন্য — দাম গৃহিণী নিজেই ঠিক করেন): '
                .$lines.'। দাম থেকে দাওয়াতের ফি কাটার পরে বাকিটা গৃহিণী পান। অ্যাপের হোম পেজে "কোন খাবারের সম্ভাব্য দাম কত রাখবেন" বোতামে পুরো তালিকা আর উনি কত পাবেন দেখা যায়।',
        ])->save();
    }
}
