<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F151 (owner, 5 Dec): a cook can have more than one number — one for WhatsApp,
 * another for calls. For the team and her area manager only; buyers never see them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 11);
            $table->string('note', 60)->nullable(); // e.g. "ছেলের নম্বর"
            $table->boolean('whatsapp')->default(false);
            $table->boolean('calls')->default(true);
            $table->timestamps();
            $table->unique(['kitchen_id', 'phone']);
            $table->index('phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_phones');
    }
};
