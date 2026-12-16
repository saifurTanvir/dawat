<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F202: recordings fetched from the Google Drive folder are remembered by Drive's file id. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_recordings', function (Blueprint $table) {
            $table->string('drive_file_id', 80)->nullable()->unique()->after('path');
        });
    }

    public function down(): void
    {
        Schema::table('call_recordings', function (Blueprint $table) {
            $table->dropUnique(['drive_file_id']);
            $table->dropColumn('drive_file_id');
        });
    }
};
