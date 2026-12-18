<?php

namespace App\Services\Money;

use App\Models\BillPayment;
use App\Models\CashEntry;
use App\Models\Settlement;
use App\Support\BnDate;
use App\Support\MoneyProof;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * F220 (owner, 18 Dec): Dawat's cash box — cash and bKash that came to Dawat and went out of it.
 * In: what riders and Operation Heads hand over, bills paid to Dawat directly, other income.
 * Out: cooks paid by Dawat, riders' and Operation Heads' pay, expenses written by hand.
 * Everything but the hand-written lines is read from the money already recorded.
 */
final class DawatCash
{
    public const TZ = 'Asia/Dhaka';

    /**
     * Every line between two Dhaka days (inclusive), oldest first.
     *
     * @return Collection<int, array{at: Carbon, what: string, who: string, method: string, in: int, out: int, kind: string}>
     */
    public function lines(string $from, string $to): Collection
    {
        [$a, $b] = $this->bounds($from, $to);

        return collect()->concat($this->settlementLines($a, $b)->all())
            ->concat($this->billLines($a, $b)->all())
            ->concat($this->handLines($from, $to)->all())
            ->sortBy('at')->values();
    }

    /** What the box held at the start of a Dhaka day, per method. @return array<string, int> */
    public function balanceBefore(string $day): array
    {
        $lines = $this->lines('2000-01-01', Carbon::parse($day, self::TZ)->subDay()->toDateString());

        $out = [];
        foreach (array_keys(MoneyProof::CHANNELS) as $m) {
            $out[$m] = (int) $lines->where('method', $m)->sum(fn ($l) => $l['in'] - $l['out']);
        }

        return $out;
    }

    /**
     * A period at a glance: opening, in, out, closing per method; the counts written in it and
     * how far each was from the book.
     *
     * @return array<string, mixed>
     */
    public function summary(string $from, string $to): array
    {
        $open = $this->balanceBefore($from);
        $lines = $this->lines($from, $to);
        $out = [];
        // F222: every channel — cash and bKash always, the rest when used
        foreach (array_keys(MoneyProof::CHANNELS) as $m) {
            if (! in_array($m, ['cash', 'bkash'], true) && $open[$m] === 0 && ! $lines->contains('method', $m)) {
                continue;
            }
            $l = $lines->where('method', $m);
            $in = (int) $l->sum('in');
            $spent = (int) $l->sum('out');
            $out[$m] = ['open' => $open[$m], 'in' => $in, 'out' => $spent, 'close' => $open[$m] + $in - $spent];
        }
        $counts = CashEntry::where('kind', 'count')->whereBetween('on', [$from, $to])->orderBy('on')->orderBy('id')->get()
            ->map(function (CashEntry $c) {
                $book = $this->balanceBefore($c->on->copy()->addDay()->toDateString())[$c->method] ?? 0;

                return ['on' => $c->on->toDateString(), 'method' => $c->method, 'counted' => (int) $c->amount_paisa, 'book' => $book, 'diff' => (int) $c->amount_paisa - $book, 'note' => $c->note];
            })->values();

        return ['from' => $from, 'to' => $to, 'methods' => $out, 'lines' => $lines, 'counts' => $counts];
    }

    /** @return array{0: Carbon, 1: Carbon} UTC bounds of Dhaka days */
    private function bounds(string $from, string $to): array
    {
        return [Carbon::parse($from, self::TZ)->startOfDay()->utc(), Carbon::parse($to, self::TZ)->endOfDay()->utc()];
    }

    private function settlementLines(Carbon $a, Carbon $b): Collection
    {
        return Settlement::whereBetween('created_at', [$a, $b])
            ->whereIn('kind', ['shahidar', 'cook', 'shahidar_pay', 'ops_head_pay'])
            ->with(['kitchen', 'shahidar'])->get()
            ->reject(fn (Settlement $s) => $s->kind === 'cook' && $s->cash_from_shahidar_id) // paid from a rider's cash, not Dawat's
            ->map(function (Settlement $s) {
                $method = self::channel($s->method);
                $amount = (int) $s->amount_paisa;
                $ref = MoneyProof::summary($s);

                return match ($s->kind) {
                    'shahidar' => ['at' => $s->created_at, 'kind' => 'from_rider', 'what' => 'নগদ জমা পেলাম', 'who' => $s->shahidar?->name ?? '—', 'method' => $method, 'ref' => $ref, 'proof' => (array) $s->proof, 'in' => $amount, 'out' => 0],
                    'cook' => ['at' => $s->created_at, 'kind' => 'cook', 'what' => 'গৃহিণীকে দিলাম', 'who' => $s->kitchen?->display_name ?? '—', 'method' => $method, 'ref' => $ref, 'proof' => (array) $s->proof, 'in' => 0, 'out' => $amount],
                    'shahidar_pay' => ['at' => $s->created_at, 'kind' => 'rider_pay', 'what' => 'রাইডারের পারিশ্রমিক', 'who' => $s->shahidar?->name ?? '—', 'method' => $method, 'ref' => $ref, 'proof' => (array) $s->proof, 'in' => 0, 'out' => $amount],
                    default => ['at' => $s->created_at, 'kind' => 'ops_pay', 'what' => 'অপারেশন হেডের পারিশ্রমিক', 'who' => $s->shahidar?->name ?? '—', 'method' => $method, 'ref' => $ref, 'proof' => (array) $s->proof, 'in' => 0, 'out' => $amount],
                };
            })->values();
    }

    /** Bills paid to Dawat directly (a rider's collection comes in with his hand-over instead). */
    private function billLines(Carbon $a, Carbon $b): Collection
    {
        return BillPayment::whereBetween('created_at', [$a, $b])->with(['bill.customer.user', 'receiver.roles'])->get()
            ->reject(fn (BillPayment $p) => $p->receiver?->hasRole(Roles::SHAHIDAR))
            ->map(fn (BillPayment $p) => [
                'at' => $p->created_at, 'kind' => 'bill', 'what' => 'বিলের টাকা ('.($p->bill?->number ?? '').')',
                'who' => $p->bill?->customer?->user?->name ?? '—', 'method' => self::channel($p->method), 'ref' => MoneyProof::summary($p), 'proof' => (array) $p->proof,
                'in' => (int) $p->amount_paisa, 'out' => 0,
            ])->values();
    }

    private function handLines(string $from, string $to): Collection
    {
        return CashEntry::whereIn('kind', ['expense', 'income', 'opening'])->whereBetween('on', [$from, $to])->get()
            ->map(fn (CashEntry $e) => [
                'at' => Carbon::parse($e->on->toDateString().' 12:00', self::TZ)->utc()->addSeconds($e->id), 'kind' => $e->kind,
                'what' => CashEntry::KINDS[$e->kind].($e->kind === 'expense' && $e->category ? ': '.(CashEntry::EXPENSES[$e->category] ?? $e->category) : ''),
                'who' => $e->note ?? '', 'method' => self::channel($e->method), 'ref' => MoneyProof::summary($e), 'proof' => (array) $e->proof,
                'in' => $e->kind === 'expense' ? 0 : (int) $e->amount_paisa, 'out' => $e->kind === 'expense' ? (int) $e->amount_paisa : 0,
            ])->values();
    }

    /** F222: a known channel, else cash. */
    public static function channel(?string $m): string
    {
        return array_key_exists((string) $m, MoneyProof::CHANNELS) ? (string) $m : 'cash';
    }

    public static function taka(int $p): string
    {
        return BnDate::taka($p);
    }
}
