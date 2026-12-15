<?php

use App\Support\AdminFeatures;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * F195 (owner, 15 Dec): leads from Meta lead-form ads come into the admin panel
 * ("গ্রাহক সেবা → অ্যাডের লিড"), so Customer Experience calls them from Dawat
 * instead of downloading them from Ads Manager.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_leads', function (Blueprint $t) {
            $t->id();
            $t->string('meta_lead_id', 40)->nullable()->unique();
            $t->string('form_id', 40)->nullable()->index();
            $t->string('form_name', 160)->nullable();
            $t->string('ad_id', 40)->nullable();
            $t->string('ad_name', 160)->nullable();
            $t->string('campaign_name', 160)->nullable();
            $t->timestamp('lead_at')->nullable()->index();
            $t->string('name', 120)->nullable();
            $t->string('phone', 20)->nullable()->index();
            $t->string('area', 60)->nullable();
            $t->boolean('outside')->default(false);
            $t->string('office', 160)->nullable();
            $t->string('people', 40)->nullable();
            $t->string('start_when', 60)->nullable();
            $t->json('answers')->nullable();
            $t->boolean('is_test')->default(false);
            $t->string('status', 20)->default('new')->index();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('called_at')->nullable();
            $t->date('follow_up_on')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
        });

        // Same people as "সমস্যা ও অনুরোধ": the cx feature (Customer Experience).
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $p = Permission::findOrCreate(AdminFeatures::PREFIX.'cx', 'web');
        Role::query()->where('name', 'Customer Experience')->where('guard_name', 'web')->first()?->givePermissionTo($p);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('form_leads');
    }
};
