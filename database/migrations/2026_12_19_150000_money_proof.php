<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F222 (owner, 19 Dec): every hand-over of money says its channel (cash, bKash, Nagad, Rocket,
 * bank), its transaction number (TrxID, bank reference, receipt/invoice number) and may carry
 * photos of the receipt. Changes to money also carry the reason they were made.
 */
return new class extends Migration
{
    private const TABLES = ['settlements', 'bill_payments', 'cash_entries'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('trx_ref', 80)->nullable();
                $t->json('proof')->nullable(); // private file paths (local disk)
                $t->index('trx_ref');
            });
        }
        Schema::table('activity_logs', function (Blueprint $t) {
            $t->string('reason', 255)->nullable()->after('changes');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', fn (Blueprint $t) => $t->dropColumn('reason'));
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['trx_ref']);
                $t->dropColumn(['trx_ref', 'proof']);
            });
        }
    }
};
