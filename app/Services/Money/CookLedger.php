<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Models\Kitchen;
use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Kitchens\CookDay;
use App\Support\BnDate;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The simple cook journey, pages 2 and 3 (owner, 3 Dec):
 *
 * - "টাকার হিসাব": every box she cooked that she has not yet said she was paid
 *   for — date, day, meal, dish, and what she gets (the price less Dawat's share,
 *   CookFees, fixed on the box when it was made; changing the fee later changes
 *   only new boxes). Each line has "টাকা বুঝে পেয়েছি".
 * - "পাওয়া টাকা": what she said she was paid for, by month.
 *
 * Her "টাকা বুঝে পেয়েছি" is the record: a box nobody had paid yet gets its own
 * Settlement (paid by Dawat), so admin's "cooks due" and the books follow; a box
 * an area manager or the team already paid her for confirms that payout. She can
 * take it back within 10 minutes.
 */
class CookLedger
{
    public const UNDO_MINUTES = 10;

    public const NOTE = 'গৃহিণী অ্যাপে জানিয়েছেন: টাকা বুঝে পেয়েছেন';

    private const COOKED = [OrderStatus::Delivered, OrderStatus::Failed];

    /** Boxes she has not confirmed being paid for, newest first. */
    public function due(Kitchen $kitchen): array
    {
        $rows = $this->boxes($kitchen)
            ->where(fn ($q) => $q->whereNull('cook_settlement_id')
                ->orWhereIn('cook_settlement_id', Settlement::where('kitchen_id', $kitchen->id)->whereNull('cook_confirmed_at')->select('id')))
            ->get()->map(fn (Order $o) => $this->line($o));

        // F222: differences from boxes changed after she was paid — they come with her next money
        $adjust = MoneyAdjustment::open()->where('party', 'kitchen')->where('party_id', $kitchen->id)->get()
            ->map(fn ($a) => ['id' => $a->id, 'amount_paisa' => (int) $a->amount_paisa, 'reason' => $a->reason, 'date' => BnDate::day($a->created_at)])->values();

        return ['rows' => $rows->values(), 'adjustments' => $adjust, 'total_paisa' => (int) $rows->sum('amount_paisa') + (int) $adjust->sum('amount_paisa'), 'cook_offer_paisa' => (int) $rows->sum('cook_offer_paisa')];
    }

    /** What she was paid for, newest month first. */
    public function paid(Kitchen $kitchen): array
    {
        $rows = $this->boxes($kitchen)
            ->whereIn('cook_settlement_id', Settlement::where('kitchen_id', $kitchen->id)->whereNotNull('cook_confirmed_at')->select('id'))
            ->get()
            ->map(fn (Order $o) => $this->line($o) + ['received_at' => $o->cookSettlement->cook_confirmed_at->toIso8601String()])
            ->sortByDesc('received_at')->values();

        $months = $rows->groupBy(fn (array $r) => Carbon::parse($r['received_at'])->timezone(DhakaTime::TZ)->format('Y-m'))
            ->map(fn (Collection $rs, string $ym) => [
                'month' => $ym,
                'label' => self::monthLabel($ym),
                'total_paisa' => (int) $rs->sum('amount_paisa'),
                'cook_offer_paisa' => (int) $rs->sum('cook_offer_paisa'), // F217
                'rows' => $rs->values(),
            ])->values();

        return ['months' => $months, 'total_paisa' => (int) $rows->sum('amount_paisa')];
    }

    /** "টাকা বুঝে পেয়েছি" on one line. */
    public function receive(Kitchen $kitchen, Order $order, User $by): void
    {
        DB::transaction(function () use ($kitchen, $order, $by) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->guard($kitchen, $order);

            if ($order->cook_settlement_id) {
                $s = Settlement::lockForUpdate()->findOrFail($order->cook_settlement_id);
                if ($s->cook_confirmed_at) {
                    throw ValidationException::withMessages(['order' => 'এটা আগেই "পেয়েছি" লেখা আছে।']);
                }
                // Paid by an area manager or the team: she confirms that payout (all its boxes).
                $s->forceFill(['cook_confirmed_at' => now(), 'cook_disputed_at' => null])->save();

                return;
            }

            // F219: on her own money day only (a payout Dawat wrote down can be confirmed any day, above).
            if (! $kitchen->paidOn(now('Asia/Dhaka'))) {
                throw ValidationException::withMessages(['order' => 'আপনার টাকার দিন '.$kitchen->payLabel().' — সেদিন "পেয়েছি" চাপবেন।']);
            }
            $food = (int) $order->food_paisa;
            $fee = (int) $order->platform_fee_paisa;
            $delivery = (int) $order->cook_delivery_paisa;
            $box = (int) $order->box_cook_paisa; // F215
            $s = Settlement::create([
                'kind' => 'cook',
                'kitchen_id' => $kitchen->id,
                'orders_count' => 1,
                'gross_paisa' => $food,
                'commission_paisa' => $fee,
                'delivery_paisa' => $delivery,
                'box_paisa' => $box,
                'amount_paisa' => $food - $fee - $delivery - $box,
                'from_date' => $order->service_date,
                'to_date' => $order->service_date,
                'note' => self::NOTE,
                'settled_by' => $by->id,
            ]);
            $s->forceFill(['cook_confirmed_at' => now()])->save();
            $order->forceFill(['cook_settlement_id' => $s->id])->save();
        });
    }

    /**
     * "সব টাকা একসাথে বুঝে পেয়েছি": every line on her list. A payout the team made
     * covers several lines, so confirming one may already settle the next.
     *
     * @return int lines confirmed
     */
    public function receiveAll(Kitchen $kitchen, User $by): int
    {
        $ids = collect($this->due($kitchen)['rows'])->pluck('order_id');
        foreach ($ids as $id) {
            try {
                $this->receive($kitchen, Order::findOrFail($id), $by);
            } catch (ValidationException) {
                // already confirmed through the same payout
            }
        }

        return $ids->count() - count($this->due($kitchen)['rows']);
    }

    /** Pressed by mistake: back to "টাকার হিসাব" within 10 minutes. */
    public function undo(Kitchen $kitchen, Order $order, User $by): void
    {
        DB::transaction(function () use ($kitchen, $order, $by) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->kitchen_id === $kitchen->id, 404);
            $s = $order->cook_settlement_id ? Settlement::lockForUpdate()->find($order->cook_settlement_id) : null;
            if (! $s?->cook_confirmed_at || $s->cook_confirmed_at->lt(now()->subMinutes(self::UNDO_MINUTES))) {
                throw ValidationException::withMessages(['order' => '১০ মিনিট পেরিয়ে গেছে, এখন আর ফেরানো যাবে না। ভুল হলে দাওয়াত টিমকে জানান।']);
            }
            if ($s->note === self::NOTE && $s->settled_by === $by->id && $s->orders_count === 1) {
                $order->forceFill(['cook_settlement_id' => null])->save();
                $s->delete();
            } else {
                $s->forceFill(['cook_confirmed_at' => null])->save();
            }
        });
    }

    private function guard(Kitchen $kitchen, Order $order): void
    {
        abort_unless($order->kitchen_id === $kitchen->id, 404);
        if (! in_array($order->status, self::COOKED, true) || $order->payment_method === 'cash_to_cook') {
            throw ValidationException::withMessages(['order' => 'এই বক্সের টাকা এখনো পাওনা হয়নি।']);
        }
    }

    private function boxes(Kitchen $kitchen)
    {
        return Order::where('kitchen_id', $kitchen->id)->whereIn('status', self::COOKED)
            ->where('payment_method', '!=', 'cash_to_cook')
            ->with(['post:id,title', 'cookSettlement'])
            ->orderByDesc('service_date')->orderBy('meal_slot');
    }

    private function line(Order $o): array
    {
        $date = Carbon::parse($o->service_date)->toDateString();
        $amount = (int) $o->food_paisa - (int) $o->platform_fee_paisa - (int) $o->cook_delivery_paisa - (int) $o->box_cook_paisa;
        $paid = $o->cook_settlement_id ? $o->cookSettlement : null;

        return [
            'order_id' => $o->id,
            'date' => $date,
            'day' => CookDay::dayName($date),
            'meal' => $o->meal_slot->label(),
            'dish' => $o->post?->title ?: 'ঘরের খাবার',
            'plates' => (int) $o->plates,
            'price_paisa' => (int) $o->food_paisa,
            'fee_paisa' => (int) $o->platform_fee_paisa + (int) $o->cook_delivery_paisa,
            'box_paisa' => (int) $o->box_cook_paisa, // F215: shown as its own line
            // F217: Dawat's fee let off by an offer — her fee shows struck through, her money the more
            'cook_offer_paisa' => (int) $o->cook_offer_paisa,
            'amount_paisa' => $amount,
            'amount' => BnDate::taka($amount),
            // Already paid by an area manager / the team and waiting for her "পেয়েছি".
            'paid_by_team' => $paid !== null && $paid->cook_confirmed_at === null,
            'can_undo' => $paid?->cook_confirmed_at !== null && $paid->cook_confirmed_at->gt(now()->subMinutes(self::UNDO_MINUTES)),
        ];
    }

    public static function monthLabel(string $ym): string
    {
        [$y, $m] = array_map('intval', explode('-', $ym));
        $names = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];

        return $names[$m - 1].' '.Order::banglaDigits((string) $y);
    }
}
