<?php

use App\Support\AdminFeatures;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** F193 (owner, 14 Dec): the day's menu, written by AI, sent to the Facebook Page with one tap. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_menu_posts', function (Blueprint $table) {
            $table->id();
            $table->date('service_date');
            $table->string('meal_slot', 16);
            $table->string('status', 16)->default('draft'); // draft, posted, failed, skipped
            $table->text('caption');
            $table->json('dishes');
            $table->boolean('ai_written')->default(false);
            $table->string('fb_post_id', 64)->nullable();
            $table->string('error', 300)->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['service_date', 'meal_slot']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate(AdminFeatures::PREFIX.'facebook', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_menu_posts');
    }
};
