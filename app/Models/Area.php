<?php

namespace App\Models;

use App\Casts\AsGeoPoint;
use App\Services\Money\CustomerPrice;
use Database\Factories\AreaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['platform_fee_type', 'platform_fee_value', 'delivery_cut_type', 'delivery_cut_value', 'name', 'slug', 'center', 'radius_m', 'delivery_fee_paisa', 'is_active', 'for_customers', 'posts_open', 'sort_order'])]
class Area extends Model
{
    /** @use HasFactory<AreaFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'center' => AsGeoPoint::class,
            'for_customers' => 'boolean',
            'posts_open' => 'boolean',
            'radius_m' => 'integer',
            'delivery_fee_paisa' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function kitchens(): HasMany
    {
        return $this->hasMany(Kitchen::class);
    }

    /** Shahidars who serve this area (an area is also a delivery zone). */
    public function shahidars(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'area_shahidar')->withTimestamps();
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * F111: areas offered when adding a regular customer — where delivery runs now
     * (admins tick them in "এলাকা"). None ticked: every active area. The area a
     * customer already has always stays in the list.
     *
     * @return array<int, string> id => name
     */
    public static function customerOptions(?int $keep = null): array
    {
        $picked = self::active()->where('for_customers', true);
        $query = (clone $picked)->exists() ? $picked->when($keep, fn ($q) => $q->orWhere('id', $keep)) : self::active();

        return $query->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all();
    }

    public const LAUNCH_TAIL = 'আপনার এলাকা তালিকায় নেই? গৃহিণী বা গ্রাহক হিসেবে এখনই নাম নিবন্ধন করে রাখুন। আপনার এলাকায় সেবা চালু হলে আমরা যোগাযোগ করব।';

    /** QA re-check: "where Dawat runs" follows the areas ticked in admin (F111), not a fixed "only Badda". */
    public static function launchNotice(): string
    {
        $names = self::active()->where('for_customers', true)->orderBy('sort_order')->orderBy('name')->pluck('name');

        return ($names->isEmpty() ? 'দাওয়াত এখন ঢাকার কয়েকটা এলাকায় চালু।' : 'দাওয়াত এখন যেসব এলাকায় চালু আছে: '.$names->join(', ', ' ও ').'।').' '.self::LAUNCH_TAIL;
    }

    /**
     * F119: areas where cooks may post and buyers see posts — where area managers work
     * (Badda for now; admins tick "পোস্ট চালু"). Null when none is ticked: no limit.
     *
     * @return list<int>|null
     */
    public static function postsOpenIds(): ?array
    {
        $ids = self::query()->where('posts_open', true)->pluck('id')->all();

        return $ids === [] ? null : $ids;
    }

    /** F119: what a cook outside those areas sees instead of "post today's food". */
    public const POSTS_CLOSED = 'এখন শুধু বাড্ডার রান্নাঘর খাবার পোস্ট দিতে পারেন, কারণ খাবার নেওয়া আর পৌঁছানোর এলাকা ম্যানেজার এখন শুধু সেখানেই আছেন। আপনার এলাকায় দাওয়াত চালু হলে পোস্ট দিতে পারবেন — আপনার নাম তালিকায় আছে, চালু হলে আমরাই জানাব।';

    /** F120: the customer's delivery charge is per plate. */
    public function deliveryFeeFor(int $plates): int
    {
        return CustomerPrice::delivery($this) * max(1, $plates);
    }
}
