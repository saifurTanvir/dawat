<?php

use App\Models\MessengerThread;
use App\Services\Ads\BaddaAds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F128 (owner, 1 Dec 09:08): "যোগাযোগ করতে হবে" gets a campaign, so the office-lunch trial's
 * people (Messenger, WhatsApp, anywhere) are listed under their own filter, shown by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_requests', function (Blueprint $table) {
            $table->string('campaign', 40)->nullable()->index()->after('tag');
        });

        // Entries already made since the office ad went live: from its Messenger chats, or numbers noted from it on WhatsApp.
        $since = BaddaAds::since('office');
        $threads = DB::table('messenger_threads')->where('created_at', '>=', $since)->pluck('id');
        $officeThreads = MessengerThread::query()->whereIn('id', $threads)->get()
            ->filter(fn ($t) => BaddaAds::adKeyOf($t) === 'office')->pluck('id');
        $phones = DB::table('ad_leads')->where('ad', 'office')->where('channel', 'whatsapp')->pluck('phone')->filter();
        DB::table('call_requests')->where('created_at', '>=', $since)
            ->where(fn ($q) => $q->whereIn('messenger_thread_id', $officeThreads)->orWhereIn('phone', $phones))
            ->update(['campaign' => 'office_trial', 'in_badda' => true]);
    }

    public function down(): void
    {
        Schema::table('call_requests', function (Blueprint $table) {
            $table->dropColumn('campaign');
        });
    }
};
