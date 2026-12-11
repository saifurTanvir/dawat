<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F186 (owner, 11 Dec): cash goes rider → Operation Head → Dawat (admin). Each hand-over
 * is said by the giver and confirmed by the one who got it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_user_id')->constrained('users');
            $table->foreignId('to_user_id')->nullable()->constrained('users'); // null: to Dawat (any admin)
            $table->unsignedInteger('amount_paisa');
            $table->unsignedInteger('orders_count')->default(0);
            $table->string('note', 200)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_note', 200)->nullable();
            $table->timestamps();
            $table->index(['to_user_id', 'confirmed_at']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('handover_id')->nullable()->after('collected_by')->constrained('cash_handovers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handover_id');
        });
        Schema::dropIfExists('cash_handovers');
    }
};
