<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F219 (owner, 18 Dec): money moves only on each person's own day. A weekly customer pays on
 * their weekday (Saturday unless set), a monthly one on their day of the month (the 1st unless
 * set); the bill is made that morning and the delivery man may take it only that day
 * (bills.collect_on). A cook can now take her money monthly too (pay_monthday).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->unsignedTinyInteger('pay_weekday')->nullable()->after('billing');
            $t->unsignedTinyInteger('pay_monthday')->nullable()->after('pay_weekday');
        });
        Schema::table('kitchens', function (Blueprint $t) {
            $t->unsignedTinyInteger('pay_monthday')->nullable()->after('pay_weekday');
        });
        Schema::table('bills', function (Blueprint $t) {
            $t->date('collect_on')->nullable()->after('due_on');
            $t->timestamp('overdue_raised_at')->nullable()->after('collect_on');
        });
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn(['collect_on', 'overdue_raised_at']));
        Schema::table('kitchens', fn (Blueprint $t) => $t->dropColumn('pay_monthday'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['pay_weekday', 'pay_monthday']));
    }
};
