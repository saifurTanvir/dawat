<?php

use App\Models\AppSetting;
use App\Services\Regular\NoAnswer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F266 (owner, 1 Jan): a customer must say "নেব" by night or the meal does not go (default), and a cook
 * with no menu by night cooks nothing that meal (default) — or the other way, for everyone or one person.
 * The rules count from 3 Jan, so nobody is surprised the night this goes live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_confirms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->date('service_date');
            $table->string('meal_slot', 20);
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['customer_id', 'service_date', 'meal_slot']);
        });
        Schema::table('customers', fn (Blueprint $t) => $t->string('no_answer', 10)->nullable()->after('max_price_paisa'));
        Schema::table('kitchens', fn (Blueprint $t) => $t->string('no_menu', 10)->nullable());
        Schema::table('kitchen_days_off', fn (Blueprint $t) => $t->string('reason', 20)->nullable());

        if (AppSetting::get(NoAnswer::KEY) === []) {
            AppSetting::put(NoAnswer::KEY, ['customer' => 'skip', 'cook' => 'off', 'from' => '2027-01-03']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meal_confirms');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('no_answer'));
        Schema::table('kitchens', fn (Blueprint $t) => $t->dropColumn('no_menu'));
        Schema::table('kitchen_days_off', fn (Blueprint $t) => $t->dropColumn('reason'));
    }
};
