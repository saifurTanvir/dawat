<?php

use App\Models\AppSetting;
use App\Services\Money\DeliveryFees;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 3 Dec:
 * - The cook types her own price again, so the admin's per-kitchen price goes
 *   (it only ever existed on staging).
 * - The customer's delivery charge per plate: for everyone, per zone, or per
 *   area. An area's own charge becomes optional (empty = its zone's or
 *   everyone's). Prices stay the same: the most common area charge today
 *   becomes everyone's, and areas with exactly that charge drop their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('kitchens', 'regular_price_paisa')) {
            Schema::table('kitchens', fn (Blueprint $table) => $table->dropColumn('regular_price_paisa'));
        }

        Schema::table('areas', fn (Blueprint $table) => $table->unsignedInteger('delivery_fee_paisa')->nullable()->default(null)->change());

        if (AppSetting::find(DeliveryFees::KEY) === null) {
            $common = (int) (DB::table('areas')->where('is_active', true)->whereNotNull('delivery_fee_paisa')
                ->selectRaw('delivery_fee_paisa, COUNT(*) AS n')->groupBy('delivery_fee_paisa')
                ->orderByDesc('n')->orderBy('delivery_fee_paisa')->value('delivery_fee_paisa') ?? 0);
            AppSetting::put(DeliveryFees::KEY, ['global' => $common, 'zones' => []]);
            DB::table('areas')->where('delivery_fee_paisa', $common)->update(['delivery_fee_paisa' => null]);
        }

        // The bot's cook facts now say she sets the price and may add photos.
        DB::table('bot_facts')->where('feature', 'সহজ গৃহিণী জার্নি')->delete();
        (require __DIR__.'/2026_12_03_010100_bot_facts_simple_cook_journey.php')->up();
    }

    public function down(): void
    {
        $global = (int) (AppSetting::get(DeliveryFees::KEY)['global'] ?? 0);
        DB::table('areas')->whereNull('delivery_fee_paisa')->update(['delivery_fee_paisa' => $global]);
        Schema::table('areas', fn (Blueprint $table) => $table->unsignedInteger('delivery_fee_paisa')->default(0)->nullable(false)->change());
    }
};
