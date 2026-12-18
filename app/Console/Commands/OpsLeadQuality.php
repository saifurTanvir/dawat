<?php

namespace App\Console\Commands;

use App\Models\FormLead;
use Illuminate\Console\Command;

/** Read-only: how the office-lunch leads (F195/F204) are doing, per ad — no names or numbers. */
class OpsLeadQuality extends Command
{
    protected $signature = 'ops:lead-quality {--days=30}';

    protected $description = 'Lead counts per ad/source, status, area, people and start, without personal data';

    public function handle(): int
    {
        $leads = FormLead::where('is_test', false)->where('lead_at', '>=', now()->subDays((int) $this->option('days')))->get();
        $this->line('leads: '.$leads->count().' (inside areas '.$leads->where('outside', false)->count().', outside '.$leads->where('outside', true)->count().')');
        $line = fn ($g) => collect(FormLead::STATUSES)->keys()->map(fn ($s) => $s.'='.$g->where('status', $s)->count())->filter(fn ($x) => ! str_ends_with($x, '=0'))->implode(' ');
        $this->line('-- by ad / source');
        $leads->groupBy(fn ($l) => ($l->ad_name ?: '-').' | '.($l->campaign_name ?: '-'))->each(fn ($g, $k) => $this->line(sprintf('%3d  %s  [inside %d] %s', $g->count(), $k, $g->where('outside', false)->count(), $line($g))));
        $this->line('-- status overall: '.$line($leads).' | called at least once: '.$leads->whereNotNull('called_at')->count());
        foreach (['area' => 'area', 'people' => 'people', 'start_when' => 'start'] as $f => $label) {
            $this->line("-- $label: ".$leads->countBy(fn ($l) => $l->{$f} ?: '-')->sortDesc()->map(fn ($n, $k) => "$k=$n")->implode(', '));
        }
        $this->line('-- by day (Dhaka): '.$leads->countBy(fn ($l) => $l->lead_at?->timezone('Asia/Dhaka')->format('d M'))->map(fn ($n, $k) => "$k=$n")->implode(', '));
        $this->line('-- by hour (Dhaka): '.$leads->countBy(fn ($l) => $l->lead_at?->timezone('Asia/Dhaka')->format('H'))->sortKeys()->map(fn ($n, $k) => "{$k}h=$n")->implode(' '));

        return self::SUCCESS;
    }
}
