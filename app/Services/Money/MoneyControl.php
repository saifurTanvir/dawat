<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\Bill;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Orders\Settlements;
use App\Services\Push\Push;
use App\Support\Activity;
use App\Support\BnDate;
use App\Support\MoneyProof;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F222 (owner, 19 Dec): "টাকার নিয়ন্ত্রণ" — every box's money along one path:
 *   customer → rider → (Operation Head) → Dawat → cook, and Dawat → rider/Operation Head (their pay).
 * A step moves forward in order; it moves back from the end of the path (the steps after it
 * are undone first, and the page says which). Every change carries a reason (activity log).
 */
final class MoneyControl
{
    public const STEPS = ['customer' => 'গ্রাহক', 'cash' => 'নগদ কোথায়', 'cook' => 'গৃহিণী', 'rider_pay' => 'রাইডারের পারিশ্রমিক'];

    /** What a cook gets for a box. */
    public static function cookGets(Order $o): int
    {
        return (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa;
    }

    /**
     * Where each step of a box's money stands.
     *
     * @return array<string, array{state: string, label: string, color: string}>
     */
    public static function stages(Order $o): array
    {
        $cooked = in_array($o->status, [OrderStatus::Delivered, OrderStatus::Failed], true);
        $selfPaid = $o->payment_method === 'cash_to_cook';

        $customer = match (true) {
            ! $cooked => ['none', '—', 'gray'],
            $o->paid_at !== null => ['paid', 'দিয়েছেন', 'success'],
            $o->bill_id !== null => ['billed', 'বিলে', 'info'],
            $o->status === OrderStatus::Failed => ['none', 'পৌঁছায়নি', 'gray'],
            default => ['due', 'দেননি', 'danger'],
        };
        $cash = match (true) {
            $o->paid_at === null || $selfPaid => ['none', '—', 'gray'],
            $o->shahidar_settlement_id !== null => ['dawat', 'দাওয়াত পেয়েছে', 'success'],
            $o->handover?->confirmed_at && $o->handover->to_user_id => ['ops', 'অপারেশন হেডের হাতে', 'warning'],
            default => ['rider', ($o->collector?->name ?? 'রাইডার').'-এর হাতে', 'warning'],
        };
        $s = $o->cookSettlement;
        $cook = match (true) {
            ! $cooked || $selfPaid => ['none', $selfPaid ? 'গ্রাহক নিজে দিয়েছেন' : '—', 'gray'],
            $o->cook_settlement_id === null => ['due', 'দেওয়া হয়নি', 'danger'],
            $s?->cook_disputed_at && ! $s->cook_confirmed_at => ['disputed', 'বলছেন পাননি', 'danger'],
            $s?->cook_confirmed_at !== null => ['confirmed', 'পেয়েছেন ✓', 'success'],
            default => ['paid', 'দিয়েছি', 'info'],
        };
        $riderPay = match (true) {
            $o->status !== OrderStatus::Delivered || ! $o->shahidar_fee_paisa => ['none', '—', 'gray'],
            $o->shahidar_pay_settlement_id !== null => ['paid', 'দিয়েছি', 'success'],
            default => ['due', 'দেওয়া হয়নি', 'warning'],
        };

        return collect(compact('customer', 'cash', 'cook', 'riderPay'))
            ->mapWithKeys(fn ($v, $k) => [$k === 'riderPay' ? 'rider_pay' : $k => ['state' => $v[0], 'label' => $v[1], 'color' => $v[2]]])->all();
    }

    /**
     * The moves a step can make now: [target => label], forward and back.
     *
     * @return array<string, string>
     */
    public static function moves(Order $o, string $step): array
    {
        $st = self::stages($o)[$step]['state'];

        return match ($step) {
            'customer' => match ($st) {
                'due' => ['paid' => 'টাকা পাওয়া গেছে'],
                'paid' => ['due' => 'আসলে দেননি — উল্টান'],
                default => [],
            },
            'cash' => match ($st) {
                'rider', 'ops' => ['dawat' => 'দাওয়াত পেয়েছে'],
                'dawat' => ['rider' => 'দাওয়াত পায়নি — উল্টান'],
                default => [],
            },
            'cook' => match ($st) {
                'due' => ['paid' => 'গৃহিণীকে দিয়েছি'],
                'paid', 'disputed' => ['confirmed' => 'পেয়েছেন বলে ধরুন', 'due' => 'দেওয়া হয়নি — উল্টান'],
                'confirmed' => ['due' => 'দেওয়া হয়নি — উল্টান'],
                default => [],
            },
            'rider_pay' => match ($st) {
                'due' => ['paid' => 'পারিশ্রমিক দিয়েছি'],
                'paid' => ['due' => 'দেওয়া হয়নি — উল্টান'],
                default => [],
            },
            default => [],
        };
    }

    /** What moving back also undoes — shown before it is done. */
    public static function undoes(Order $o, string $step, string $to): array
    {
        $out = [];
        if ($step === 'customer' && $to === 'due' && $o->shahidar_settlement_id) {
            $out[] = 'দাওয়াতে জমা থেকে এই বক্সের '.BnDate::taka($o->totalPaisa()).' বাদ যাবে';
        }

        return $out;
    }

    /**
     * Move one step of these boxes. $data: reason, collector_id (customer→paid), method, trx_ref, proof.
     *
     * @param  Collection<int, Order>  $orders
     */
    public function move(Collection $orders, string $step, string $to, User $by, array $data): int
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        $back = in_array($to, ['due', 'rider'], true);
        if ($back && $reason === '') {
            throw ValidationException::withMessages(['reason' => 'উল্টানোর কারণ লিখুন।']);
        }
        $orders = $orders->filter(fn (Order $o) => array_key_exists($to, self::moves($o, $step)))->values();
        if ($orders->isEmpty()) {
            throw ValidationException::withMessages(['orders' => 'বেছে নেওয়া বক্সে এই বদল চলে না।']);
        }

        return Activity::because($reason ?: null, fn () => DB::transaction(function () use ($orders, $step, $to, $by, $data) {
            match ($step.':'.$to) {
                'customer:paid' => $this->customerPaid($orders, $by, $data),
                'customer:due' => $orders->each(fn (Order $o) => $this->customerUnpaid($o)),
                'cash:dawat' => $this->cashToDawat($orders, $by, $data),
                'cash:rider' => $orders->each(fn (Order $o) => $this->detach($o, 'shahidar_settlement_id', $o->totalPaisa())),
                'cook:paid' => $this->cookPaid($orders, $by, $data),
                'cook:confirmed' => Settlement::whereIn('id', $orders->pluck('cook_settlement_id'))->update(['cook_confirmed_at' => now(), 'cook_disputed_at' => null]),
                'cook:due' => $orders->each(fn (Order $o) => $this->detach($o, 'cook_settlement_id', self::cookGets($o))),
                'rider_pay:paid' => $this->riderPaid($orders, $by, $data),
                'rider_pay:due' => $orders->each(fn (Order $o) => $this->detach($o, 'shahidar_pay_settlement_id', (int) $o->shahidar_fee_paisa)),
            };

            return $orders->count();
        }));
    }

    private function customerPaid(Collection $orders, User $by, array $data): void
    {
        $collector = User::find($data['collector_id'] ?? null);
        $dawat = $collector === null || $collector->isAdmin();
        Order::whereIn('id', $orders->pluck('id'))->update([
            'paid_at' => now(), 'collected_by' => $collector?->id ?? $by->id, 'payment_method' => 'cash',
        ]);
        if ($dawat) {
            // straight to Dawat: settled at once, with its channel and proof
            $this->cashToDawat(Order::whereIn('id', $orders->pluck('id'))->get(), $by, $data, $by);
        }
    }

    private function customerUnpaid(Order $o): void
    {
        if ($o->shahidar_settlement_id) {
            $this->detach($o, 'shahidar_settlement_id', $o->totalPaisa());
        }
        $o->forceFill(['paid_at' => null, 'collected_by' => null, 'handover_id' => null])->save();
    }

    /** Dawat got these boxes' cash: one settlement per person who held it. */
    private function cashToDawat(Collection $orders, User $by, array $data, ?User $holder = null): void
    {
        Order::with('handover')->whereIn('id', $orders->pluck('id'))->get()->groupBy(fn (Order $o) => $holder?->id ?? CashHandovers::holderOf($o))
            ->each(function (Collection $g, $holderId) use ($by, $data) {
                $cash = (int) $g->sum(fn (Order $o) => $o->totalPaisa());
                $s = Settlement::create([
                    'kind' => 'shahidar', 'shahidar_id' => $holderId ?: $by->id, 'orders_count' => $g->count(), 'gross_paisa' => $cash,
                    'cook_paid_paisa' => 0, 'amount_paisa' => $cash, 'from_date' => $g->min('service_date'), 'to_date' => $g->max('service_date'),
                    'note' => 'টাকার নিয়ন্ত্রণ থেকে', 'settled_by' => $by->id,
                ]);
                MoneyProof::save($s, $data);
                Order::whereIn('id', $g->pluck('id'))->update(['shahidar_settlement_id' => $s->id]);
            });
    }

    private function cookPaid(Collection $orders, User $by, array $data): void
    {
        $orders->groupBy('kitchen_id')->each(function (Collection $g, $kitchenId) use ($by, $data) {
            $k = Kitchen::findOrFail($kitchenId);
            $s = app(Settlements::class)->payCook($k, $by, $data['reason'] ?? null, null, $g->pluck('id')->all());
            MoneyProof::save($s, $data);
            Push::toUser($k->user_id, 'দাওয়াত আপনাকে '.BnDate::taka((int) $s->amount_paisa).' দিয়েছে 💰',
                MoneyProof::label($s->method).(filled($s->trx_ref) ? ' ('.$s->trx_ref.')' : '').' — পেলে অ্যাপে "পেয়েছি" চাপুন।', '/cook/paid', 'cook-paid-'.$s->id);
        });
    }

    private function riderPaid(Collection $orders, User $by, array $data): void
    {
        $orders->groupBy('shahidar_id')->each(function (Collection $g, $riderId) use ($by, $data) {
            $s = app(ShahidarPay::class)->pay(User::findOrFail($riderId), $by, $data['reason'] ?? null, $g->pluck('id')->all());
            MoneyProof::save($s, $data);
        });
    }

    /** Take one box out of a settlement it is in; an emptied settlement goes. */
    private function detach(Order $o, string $column, int $amount): void
    {
        $s = Settlement::lockForUpdate()->find($o->{$column});
        $o->forceFill([$column => null])->save();
        if (! $s) {
            return;
        }
        if ($s->orders_count <= 1 && ! Order::where($column, $s->id)->exists()) {
            MoneyAdjustment::where('settlement_id', $s->id)->update(['settlement_id' => null, 'settled_at' => null]);
            $s->delete();

            return;
        }
        $s->forceFill([
            'orders_count' => max(0, $s->orders_count - 1),
            'gross_paisa' => max(0, (int) $s->gross_paisa - ($column === 'cook_settlement_id' ? (int) $o->food_paisa : $amount)),
            'amount_paisa' => (int) $s->amount_paisa - $amount,
        ])->save();
    }

    /** Fields the admin may change on a box. */
    public const EDITABLE = [
        'plates' => 'প্লেট', 'food_paisa' => 'খাবারের দাম', 'delivery_fee_paisa' => 'ডেলিভারি চার্জ', 'box_customer_paisa' => 'বক্সের ভাগ (গ্রাহক)', 'flat_paisa' => 'নির্দিষ্ট দামের ফারাক (±)',
        'offer_paisa' => 'অফার ছাড় (−)', 'receiver_paisa' => 'রিসিভার (±)', 'platform_fee_paisa' => 'দাওয়াতের ফি', 'cook_offer_paisa' => 'ফি মাফ',
        'cook_delivery_paisa' => 'গৃহিণীর ডেলিভারি ভাগ', 'box_cook_paisa' => 'বক্সের ভাগ (গৃহিণী)', 'shahidar_fee_paisa' => 'রাইডারের পারিশ্রমিক',
        'ops_head_fee_paisa' => 'অপারেশন হেডের পারিশ্রমিক',
    ];

    /**
     * What an edit would change: the customer's price, the cook's money, the rider's pay, Dawat's
     * part — and the adjustments it leaves for anyone already paid.
     *
     * @return array{before: array<string,int>, after: array<string,int>, adjustments: list<array{party: string, party_id: int, amount: int, who: string}>}
     */
    public function preview(Order $o, array $changes): array
    {
        $after = (clone $o)->forceFill(array_intersect_key($changes, self::EDITABLE + ['status' => 1]));
        $sum = fn (Order $x) => [
            'customer' => $x->totalPaisa(), 'cook' => self::cookGets($x), 'rider' => (int) $x->shahidar_fee_paisa,
            'dawat' => $x->totalPaisa() - self::cookGets($x) - (int) $x->shahidar_fee_paisa - (int) $x->ops_head_fee_paisa - (int) $x->box_customer_paisa - (int) $x->box_cook_paisa,
        ];
        $b = $sum($o);
        $a = $sum($after);
        $adj = [];
        if ($o->cook_settlement_id && $a['cook'] !== $b['cook']) {
            $adj[] = ['party' => 'kitchen', 'party_id' => (int) $o->kitchen_id, 'amount' => $a['cook'] - $b['cook'], 'who' => $o->kitchen?->display_name ?? 'গৃহিণী'];
        }
        if ($o->shahidar_pay_settlement_id && $a['rider'] !== $b['rider']) {
            $adj[] = ['party' => 'rider', 'party_id' => (int) $o->shahidar_id, 'amount' => $a['rider'] - $b['rider'], 'who' => $o->shahidar?->name ?? 'রাইডার'];
        }
        $billPaid = $o->bill_id && Bill::whereKey($o->bill_id)->where('status', 'paid')->exists();
        if (($o->paid_at || $billPaid) && $o->customer_id && $a['customer'] !== $b['customer']) {
            $adj[] = ['party' => 'customer', 'party_id' => (int) $o->customer_id, 'amount' => $b['customer'] - $a['customer'], 'who' => $o->recipient()?->name ?? 'গ্রাহক'];
        }

        return ['before' => $b, 'after' => $a, 'adjustments' => $adj];
    }

    /** Change a box's money: the box is fixed, open bills re-add, the already-paid get adjustments. */
    public function edit(Order $o, array $changes, string $reason, User $by): Order
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'কেন বদলাচ্ছেন লিখুন।']);
        }
        $changes = array_intersect_key($changes, self::EDITABLE + ['status' => 1]);

        return Activity::because($reason, fn () => DB::transaction(function () use ($o, $changes, $reason, $by) {
            $o = Order::lockForUpdate()->findOrFail($o->id);
            $p = $this->preview($o, $changes);
            $o->forceFill($changes)->save();
            foreach ($p['adjustments'] as $a) {
                MoneyAdjustment::create(['party' => $a['party'], 'party_id' => $a['party_id'], 'amount_paisa' => $a['amount'], 'order_id' => $o->id,
                    'reason' => mb_substr('বক্স '.$o->code().': '.$reason, 0, 255), 'created_by' => $by->id]);
            }
            // a box in an open bill: the bill follows
            if ($o->bill_id && ($bill = Bill::lockForUpdate()->find($o->bill_id)) && in_array($bill->status, ['open', 'partial'], true)) {
                $bill->forceFill(['total_paisa' => (int) Order::where('bill_id', $bill->id)->get()->sum(fn (Order $x) => $x->totalPaisa())])->save();
            }
            // money already handed to Dawat for this box: the hand-over follows the new price
            if ($o->shahidar_settlement_id && $p['after']['customer'] !== $p['before']['customer']) {
                $d = $p['after']['customer'] - $p['before']['customer'];
                Settlement::whereKey($o->shahidar_settlement_id)->update(['gross_paisa' => DB::raw('gross_paisa + '.$d), 'amount_paisa' => DB::raw('amount_paisa + '.$d)]);
            }

            return $o->fresh();
        }));
    }

    /** Square an adjustment by hand (a customer refund, or one paid separately). */
    public function settleAdjustment(MoneyAdjustment $a, User $by, array $data): void
    {
        Activity::because($data['reason'] ?? null, function () use ($a, $data) {
            $a->forceFill(['settled_at' => now()])->save();
            MoneyProof::save($a, $data);
        });
    }
}
