<?php

namespace App\Console\Commands;

use App\Services\Orders\Billing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bills:issue')]
#[Description('Bills on each customer\'s bill day (F39, F219); unpaid ones after their day go to CX')]
class IssueBills extends Command
{
    public function handle(Billing $billing): int
    {
        $billing->raiseOverdue(); // F219: yesterday's unpaid bills → Customer Experience
        $bills = $billing->issueDue();
        if ($bills->isNotEmpty()) {
            $this->info("Issued {$bills->count()} bill(s).");
        }

        return self::SUCCESS;
    }
}
