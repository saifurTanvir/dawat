<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F252 (owner, 30 Dec): the bot also answers WhatsApp (its own number, Cloud API). A chat is now a
 * Messenger or a WhatsApp chat; for WhatsApp the id is the person's WhatsApp number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_threads', function (Blueprint $table) {
            $table->string('channel', 12)->default('messenger')->after('id');
            $table->dropUnique(['psid']);
            $table->unique(['channel', 'psid']);
        });
    }

    public function down(): void
    {
        Schema::table('messenger_threads', function (Blueprint $table) {
            $table->dropUnique(['channel', 'psid']);
            $table->unique('psid');
            $table->dropColumn('channel');
        });
    }
};
