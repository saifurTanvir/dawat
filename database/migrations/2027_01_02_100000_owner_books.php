<?php

use App\Support\OwnerBooks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F267 (owner, 2 Jan 2027): the owner's income-expense book, moved from his Google Sheet into the system.
 * Only his account opens it (App\Support\OwnerBooks). The rows themselves never go into this public repo:
 * he (or Claude on his screen) pastes them in from the page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_book_entries', function (Blueprint $table) {
            $table->id();
            $table->date('on');
            $table->string('type', 10); // income | expense
            $table->string('category', 60);
            $table->string('description', 200);
            $table->bigInteger('amount_paisa');
            $table->string('note', 300)->nullable();
            $table->timestamps();
            $table->index(['on', 'type']);
        });

        Schema::create('owner_book_budgets', function (Blueprint $table) {
            $table->id();
            $table->date('month'); // first day of the month
            $table->string('category', 60);
            $table->bigInteger('amount_paisa');
            $table->timestamps();
            $table->unique(['month', 'category']);
        });

        OwnerBooks::pin();
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_book_budgets');
        Schema::dropIfExists('owner_book_entries');
    }
};
