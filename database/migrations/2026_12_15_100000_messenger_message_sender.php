<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F194 (owner, 15 Dec): which staff member answered a chat from the admin panel. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_messages', function (Blueprint $t) {
            $t->foreignId('sent_by')->nullable()->after('by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messenger_messages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sent_by');
        });
    }
};
