<?php

use App\Support\AdminFeatures;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * F184 (owner, 11 Dec): the Operation Head gives every trip its delivery man, and earns a
 * share (5%) of the delivery charge of each box delivered on a trip she set. Stamped on the
 * box as it is delivered, paid by Dawat like an area manager's pay.
 */
return new class extends Migration
{
    public const ROLE = 'Operation Head';

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('ops_head_id')->nullable()->after('shahidar_pay_settlement_id')->constrained('users')->nullOnDelete();
            $t->timestamp('dispatched_at')->nullable()->after('ops_head_id');
            $t->unsignedInteger('ops_head_fee_paisa')->nullable()->after('dispatched_at');
            $t->foreignId('ops_head_pay_settlement_id')->nullable()->after('ops_head_fee_paisa')->constrained('settlements')->nullOnDelete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        if (! Role::query()->where('name', self::ROLE)->where('guard_name', 'web')->exists()) {
            $role = Role::create(['name' => self::ROLE, 'guard_name' => 'web']);
            $keys = array_values(array_intersect(['dispatch', 'orders', 'shahidars'], array_keys(AdminFeatures::FEATURES)));
            $role->syncPermissions(array_map(fn ($k) => Permission::findOrCreate(AdminFeatures::PREFIX.$k, 'web'), $keys));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('ops_head_pay_settlement_id');
            $t->dropColumn('ops_head_fee_paisa');
            $t->dropColumn('dispatched_at');
            $t->dropConstrainedForeignId('ops_head_id');
        });
        $role = Role::query()->where('name', self::ROLE)->where('guard_name', 'web')->first();
        if ($role && ! $role->users()->exists()) {
            $role->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
