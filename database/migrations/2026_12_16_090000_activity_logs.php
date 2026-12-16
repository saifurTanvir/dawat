<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F201: who logged in, who did what in the admin panel / staff app. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('who', 120)->nullable(); // name/phone at the time (kept if the user is deleted)
            $table->string('role', 60)->nullable();
            $table->string('event', 20)->index(); // login, login_failed, logout, page, created, updated, deleted
            $table->string('subject_type', 80)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('label', 255)->nullable();
            $table->json('changes')->nullable();
            $table->string('path', 191)->nullable();
            $table->string('channel', 10)->nullable(); // admin, app, api
            $table->string('ip', 45)->nullable();
            $table->string('device', 120)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['user_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        // Older than 180 days: one gzip'd JSON-lines blob per month, so the main table stays
        // light and the old lines still go out with the nightly database backup.
        Schema::create('activity_log_archives', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->index(); // 2026-06
            $table->unsignedInteger('rows');
            $table->binary('data');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log_archives');
        Schema::dropIfExists('activity_logs');
    }
};
