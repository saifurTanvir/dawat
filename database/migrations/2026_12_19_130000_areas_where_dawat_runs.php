<?php

use App\Models\Area;
use App\Support\Geo\GeoPoint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F223 (owner, 19 Dec): where Dawat runs now — Banasree, Aftabnagar, Bashundhara, Nadda, all of Badda,
 * Gulshan 2, Banani, Mohakhali, Niketan, Baridhara and the Badda side of Hatirjheel. Niketan and that
 * side of Hatirjheel are new areas; all of these are offered when a customer is added. Areas already
 * ticked stay ticked (admins can untick them in "এলাকা").
 */
return new class extends Migration
{
    private const NEW = [
        // slug, name, lat, lng, radius (centres approximate — fix in admin "এলাকা")
        ['niketan', 'নিকেতন', 23.7728, 90.4098, 600],
        ['hatirjheel-badda', 'হাতিরঝিল (মেরুল বাড্ডা-রামপুরার পাশ)', 23.7682, 90.4172, 700],
    ];

    private const RUNS = [
        'banasree', 'aftabnagar', 'bashundhara', 'nadda',
        'uttar-badda', 'madhya-badda', 'dakkhin-badda', 'merul-badda', 'shahjadpur',
        'gulshan-2', 'banani', 'mohakhali', 'niketan', 'baridhara', 'hatirjheel-badda',
    ];

    public function up(): void
    {
        // The delivery fee most areas customers can pick already have (their neighbours).
        $fee = (int) (Area::where('is_active', true)->where('for_customers', true)->selectRaw('delivery_fee_paisa, COUNT(*) AS n')
            ->groupBy('delivery_fee_paisa')->orderByDesc('n')->value('delivery_fee_paisa') ?? 0);
        $order = (int) Area::max('sort_order');
        foreach (self::NEW as [$slug, $name, $lat, $lng, $radius]) {
            if (Area::where('slug', $slug)->exists()) {
                continue;
            }
            Area::create([
                'slug' => $slug, 'name' => $name, 'center' => GeoPoint::make($lat, $lng), 'radius_m' => $radius,
                'delivery_fee_paisa' => $fee, 'is_active' => true, 'sort_order' => ++$order,
            ]);
        }
        DB::table('areas')->whereIn('slug', self::RUNS)->update(['for_customers' => true, 'is_active' => true, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('areas')->whereIn('slug', array_column(self::NEW, 0))->delete();
    }
};
