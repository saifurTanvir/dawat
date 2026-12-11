<?php

use App\Support\AdminFeatures;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * F181 (owner, 11 Dec): the "Customer Experience" staff role for the owner's
 * clone — the person who watches the bots, talks to customers, cooks and area
 * managers, signs up offices and pairs cooks. Everything except money and the
 * cutoffs; admins can change it later from "স্টাফের ভূমিকা".
 */
return new class extends Migration
{
    public const NAME = 'Customer Experience';

    public const FEATURES = ['contacts', 'kitchens', 'customers', 'orders', 'shahidars', 'import', 'reports', 'stats'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::query()->where('name', self::NAME)->where('guard_name', 'web')->first();
        if ($role) {
            return; // made by hand already — leave what the admin chose
        }
        $role = Role::create(['name' => self::NAME, 'guard_name' => 'web']);
        $keys = array_values(array_intersect(self::FEATURES, array_keys(AdminFeatures::FEATURES)));
        $role->syncPermissions(array_map(fn ($k) => Permission::findOrCreate(AdminFeatures::PREFIX.$k, 'web'), $keys));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $role = Role::query()->where('name', self::NAME)->where('guard_name', 'web')->first();
        if ($role && ! $role->users()->exists()) {
            $role->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
