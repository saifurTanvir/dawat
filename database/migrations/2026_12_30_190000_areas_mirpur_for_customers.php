<?php

use App\Models\Area;
use App\Support\Geo\GeoPoint;
use App\Support\Geo\ServiceAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F258 (owner, 30 Dec): Mirpur is offered when a customer is added — from a lead and as a new customer
 * (Mirpur Kazipara was missing). The Mirpur side of ServiceAreas is ticked "গ্রাহকের জন্য"; an area
 * missing from the table is added. Admins can untick any in "এলাকা".
 */
return new class extends Migration
{
    private const MIRPUR = [
        'mirpur-1', 'mirpur-2', 'mirpur-6', 'mirpur-10', 'mirpur-11', 'mirpur-12', 'mirpur-13', 'mirpur-14',
        'pallabi', 'rupnagar', 'kazipara', 'shewrapara', 'kafrul', 'agargaon', 'kallyanpur', 'gabtoli',
    ];

    public function up(): void
    {
        // The delivery fee most areas customers can pick already have.
        $fee = (int) (Area::where('is_active', true)->where('for_customers', true)->selectRaw('delivery_fee_paisa, COUNT(*) AS n')
            ->groupBy('delivery_fee_paisa')->orderByDesc('n')->value('delivery_fee_paisa') ?? 0);
        $order = (int) Area::max('sort_order');
        foreach (ServiceAreas::all() as [$slug, $name, $lat, $lng, $radius]) {
            if (in_array($slug, self::MIRPUR, true) && ! Area::where('slug', $slug)->exists()) {
                Area::create([
                    'slug' => $slug, 'name' => $name, 'center' => GeoPoint::make($lat, $lng), 'radius_m' => $radius,
                    'delivery_fee_paisa' => $fee, 'is_active' => true, 'sort_order' => ++$order,
                ]);
            }
        }
        // Areas with no fee of their own get the usual one.
        DB::table('areas')->whereIn('slug', self::MIRPUR)->where('delivery_fee_paisa', 0)->update(['delivery_fee_paisa' => $fee]);
        DB::table('areas')->whereIn('slug', self::MIRPUR)->update(['for_customers' => true, 'is_active' => true, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('areas')->whereIn('slug', self::MIRPUR)->update(['for_customers' => false]);
    }
};
