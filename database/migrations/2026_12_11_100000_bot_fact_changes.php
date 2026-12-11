<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F183 (owner, 11 Dec): staff changes to "বটের জ্ঞান" wait for an admin. The bot keeps
 * reading the old text until an admin approves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_fact_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bot_fact_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 10); // create | update
            $t->json('data');
            $t->json('before')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('status', 10)->default('pending')->index(); // pending | approved | rejected
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_fact_changes');
    }
};
