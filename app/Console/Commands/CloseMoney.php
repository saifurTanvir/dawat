<?php

namespace App\Console\Commands;

use App\Services\Money\MoneyCloses;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('money:close {kind? : day|week|month} {--from=} {--to=}')]
#[Description('Close the day at 10pm, the week on Saturday night, the month on its last night (F221)')]
class CloseMoney extends Command
{
    public function handle(MoneyCloses $closes): int
    {
        $runs = $this->argument('kind')
            ? [[$this->argument('kind'), $this->option('from') ?? now('Asia/Dhaka')->toDateString(), $this->option('to') ?? now('Asia/Dhaka')->toDateString()]]
            : MoneyCloses::due(now());
        foreach ($runs as [$kind, $from, $to]) {
            $c = $closes->close($kind, $from, $to);
            $this->info("Closed {$kind} {$from}–{$to}: ".($c->totals['mismatches'] ?? 0).' mismatch(es).');
        }

        return self::SUCCESS;
    }
}
