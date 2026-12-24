<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner (24 Dec): store apps get notifications the phone's own way (Firebase), one token per app on a phone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 512);
            $table->char('token_hash', 64)->unique();
            $table->string('app', 12); // customer | cook | delivery
            $table->string('platform', 10); // android | ios
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'app']);
        });
        Schema::table('users', fn (Blueprint $t) => $t->timestamp('deletion_requested_at')->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('deletion_requested_at'));
    }
};
