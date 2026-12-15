<?php

namespace App\Console\Commands;

use App\Services\Ads\LeadAds;
use Illuminate\Console\Command;

/** F195: brings new lead-form leads from Meta into "অ্যাডের লিড". */
class AdsPullLeads extends Command
{
    protected $signature = 'ads:pull-leads';

    protected $description = 'Fetch new Meta lead-form leads';

    public function handle(LeadAds $ads): int
    {
        $r = $ads->pull();
        $this->line($r['ok'] ? "new leads: {$r['new']}" : 'failed: '.$r['error']);

        return self::SUCCESS;
    }
}
