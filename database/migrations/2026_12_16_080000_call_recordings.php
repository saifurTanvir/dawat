<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F200: Customer Experience call recordings and their free, on-server transcripts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_recordings', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->string('original_name', 191);
            $table->string('phone', 20)->nullable()->index();
            $table->timestamp('called_at')->nullable()->index();
            $table->unsignedInteger('seconds')->nullable();
            $table->string('status', 20)->default('waiting')->index(); // waiting, done, failed
            $table->longText('transcript')->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedInteger('took_seconds')->nullable();
            $table->foreignId('form_lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('transcribed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_recordings');
    }
};
