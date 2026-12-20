<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner (20 Dec): a pair goes to another cook for a few days, then back by itself. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pairing_temps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();          // the stand-in cook
            $table->foreignId('shahidar_id')->constrained('users')->cascadeOnDelete(); // the area manager meanwhile
            $table->foreignId('back_kitchen_id')->nullable()->constrained('kitchens')->nullOnDelete();
            $table->foreignId('back_shahidar_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 255);
            $table->boolean('move_today')->default(false);
            $table->foreignId('offer_grant_id')->nullable()->constrained('offer_grants')->nullOnDelete();
            $table->string('status', 12)->default('planned'); // planned | active | returned | cancelled | superseded
            $table->foreignId('pairing_id')->nullable()->constrained('pairings')->nullOnDelete(); // the stand-in pairing once started
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'starts_on']);
            $table->index(['customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pairing_temps');
    }
};
