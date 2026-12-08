<?php

namespace App\Console\Commands;

use App\Models\Kitchen;
use App\Models\Order;
use App\Services\Orders\BookingPlanner;
use Illuminate\Console\Command;

/** Why are a cook's boxes grouped (or not) under an office today? Names and ids only — no phones, no locations. */
class OpsExplainBoxes extends Command
{
    protected $signature = 'ops:explain-boxes {cook : part of the cook\'s or kitchen\'s name} {--date=}';

    protected $description = 'Show a cook\'s boxes for a day and which office drop each is in';

    public function handle(): int
    {
        $date = $this->option('date') ?: BookingPlanner::today();
        $name = (string) $this->argument('cook');
        $kitchens = Kitchen::query()->with('user')
            ->where(fn ($q) => $q->where('display_name', 'like', "%{$name}%")->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$name}%")))
            ->limit(5)->get();

        foreach ($kitchens as $k) {
            $this->line("BOX: kitchen #{$k->id} {$k->display_name} (cook: {$k->user?->name})");
            Order::query()->where('kitchen_id', $k->id)->whereDate('service_date', $date)
                ->with(['customer.user', 'customer.company', 'officeDrop.company'])->orderBy('id')->get()
                ->each(function (Order $o) {
                    $c = $o->customer;
                    $this->line(sprintf('BOX:   order #%d %s %s · customer #%s %s · customer office now: %s · in drop: %s · pairing #%s · made %s by %s',
                        $o->id, $o->meal_slot->value, $o->status->value,
                        $c?->id ?? '-', $c?->user?->name ?? '-',
                        $c?->company ? '#'.$c->company->id.' '.$c->company->name.($c->company->is_active ? '' : ' (OFF)') : 'none',
                        $o->office_drop_id ? '#'.$o->office_drop_id.' '.($o->officeDrop?->company?->name ?? '?') : 'none',
                        $o->pairing_id ?? '-', $o->created_at?->timezone('Asia/Dhaka')->format('H:i'),
                        $o->pairing_id ? 'regular' : 'other',
                    ));
                    if ($c?->company_id && $c->updated_at && $o->created_at && $c->updated_at->gt($o->created_at)) {
                        $this->line('BOX:     customer was changed after this box was made ('.$c->updated_at->timezone('Asia/Dhaka')->format('d M H:i').')');
                    }
                });
        }
        if ($kitchens->isEmpty()) {
            $this->line("BOX: no kitchen matches {$name}");
        }

        return self::SUCCESS;
    }
}
