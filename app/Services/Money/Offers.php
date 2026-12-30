<?php

namespace App\Services\Money;

use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\Offer;
use App\Models\OfferGrant;
use App\Models\Order;
use App\Models\User;
use App\Support\BnDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F211 (owner, 18 Dec): an offer on one meal. Nothing the others get changes — the cook's price,
 * the real delivery fare, the rider's and the Operation Head's pay — and Dawat's gift is kept apart:
 * - offer_paisa (≤ 0): what the customer is let off, in whole taka (food × food% + delivery × delivery%);
 *   the box's total, the bill and the cash to collect all include it.
 * - cook_offer_paisa: the part of Dawat's fee the cook keeps (Dawat's fee × cook%); her fee on the
 *   box is that much lower, so every payout of hers already counts it.
 */
final class Offers
{
    /** Run on a box as it is saved; $cookRestamped = CookFees just set her full fee again. */
    public static function stamp(Order $order, bool $cookRestamped): void
    {
        $offer = $order->offer_id ? ($order->relationLoaded('offer') && $order->offer?->id === $order->offer_id ? $order->offer : Offer::find($order->offer_id)) : null;

        // The customer's part is fixed once the box is paid or on a bill.
        if ($order->paid_at === null && $order->bill_id === null) {
            // A price cap is per plate: the box's whole price is held at cap × plates.
            $plates = max(1, (int) $order->plates);
            $order->offer_paisa = $offer ? -$offer->offPerPlate((int) $order->food_paisa, (int) $order->delivery_fee_paisa,
                (int) $order->box_customer_paisa, $plates, (int) $order->receiver_paisa) : 0;
            // Owner (30 Dec): every 5th meal's discount (Loyalty) sits beside the offer, never past the food's price.
            if ((int) $order->loyalty_paisa > 0) {
                $order->loyalty_paisa = min((int) $order->loyalty_paisa, max(0, (int) $order->food_paisa + (int) $order->offer_paisa));
                $order->offer_paisa = (int) $order->offer_paisa - (int) $order->loyalty_paisa;
            }
        }
        // The cook's part only while her fee is being worked out (not after she is paid).
        // F213: an offer given to the cook for some days wins over the meal's own offer for this part.
        if ($cookRestamped) {
            $cookOffer = $order->cook_offer_id ? Offer::find($order->cook_offer_id) : $offer;
            $waive = $cookOffer ? (int) round((int) $order->platform_fee_paisa * $cookOffer->cook_fee_pct / 100) : 0;
            $order->cook_offer_paisa = $waive;
            $order->platform_fee_paisa = (int) $order->platform_fee_paisa - $waive;
        }
    }

    /** An admin puts an offer on a meal (or takes it off with null). */
    public function apply(Order $order, ?Offer $offer, User $by): Order
    {
        return DB::transaction(function () use ($order, $offer) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->paid_at !== null || $order->bill_id !== null) {
                throw ValidationException::withMessages(['offer' => 'এই বক্সের টাকা নেওয়া হয়ে গেছে বা বিলে উঠেছে — এখন অফার বদলানো যাবে না।']);
            }
            if ($offer && ! ($offer->active ?? true)) {
                throw ValidationException::withMessages(['offer' => 'অফারটা বন্ধ করা আছে।']);
            }
            $order->offer_id = $offer?->id;
            $order->save(); // Order::saving stamps the amounts (the activity log records who changed it)

            return $order;
        });
    }

    /** What an offer has cost Dawat so far (boxes not cancelled). @return array{boxes: int, customer: int, cook: int, total: int} */
    public static function cost(Offer $offer): array
    {
        $id = (int) $offer->id;
        $row = Order::where(fn ($q) => $q->where('offer_id', $id)->orWhere('cook_offer_id', $id))->whereNotIn('status', ['cancelled'])
            ->selectRaw("COUNT(*) AS n, COALESCE(SUM(CASE WHEN offer_id = $id THEN -offer_paisa ELSE 0 END),0) AS customer,
                COALESCE(SUM(CASE WHEN COALESCE(cook_offer_id, offer_id) = $id THEN cook_offer_paisa ELSE 0 END),0) AS cook")->first();

        return ['boxes' => (int) $row->n, 'customer' => (int) $row->customer, 'cook' => (int) $row->cook, 'total' => (int) $row->customer + (int) $row->cook];
    }

    /** F213: a new box picks up an offer its customer or cook has on that day. */
    public static function fillFromGrants(Order $order): void
    {
        $date = $order->service_date?->toDateString();
        if (! $date) {
            return;
        }
        if (! $order->offer_id && $order->customer_id) {
            $order->offer_id = OfferGrant::runningOn($date)->where('customer_id', $order->customer_id)->latest('id')->value('offer_id');
        }
        if (! $order->cook_offer_id && $order->kitchen_id) {
            $order->cook_offer_id = OfferGrant::runningOn($date)->where('kitchen_id', $order->kitchen_id)->latest('id')->value('offer_id');
        }
    }

    /** F213: give an offer to a customer or a cook for some days; their boxes already made on those days get it now. */
    public function grant(Offer $offer, Customer|Kitchen $to, string $from, int $days, User $by): OfferGrant
    {
        if (! ($offer->active ?? true)) {
            throw ValidationException::withMessages(['offer' => 'অফারটা বন্ধ করা আছে।']);
        }
        $days = max(1, min(366, $days));

        return DB::transaction(function () use ($offer, $to, $from, $days, $by) {
            $customer = $to instanceof Customer;
            $grant = OfferGrant::create([
                'offer_id' => $offer->id, $customer ? 'customer_id' : 'kitchen_id' => $to->id,
                'from_date' => $from, 'to_date' => Carbon::parse($from)->addDays($days - 1)->toDateString(), 'created_by' => $by->id,
            ]);
            $this->boxes($grant)->each(function (Order $o) use ($customer, $offer) {
                $customer ? $o->offer_id = $offer->id : $o->cook_offer_id = $offer->id;
                $o->save();
            });

            return $grant;
        });
    }

    /** F213: stop a grant from today; boxes from today on lose it (ones already paid or settled keep it). */
    public function stop(OfferGrant $grant): void
    {
        DB::transaction(function () use ($grant) {
            $today = now('Asia/Dhaka')->toDateString();
            $col = $grant->customer_id ? 'offer_id' : 'cook_offer_id';
            $this->boxes($grant, $today)->where($col, $grant->offer_id)->each(function (Order $o) use ($col) {
                $o->{$col} = null;
                $o->save();
            });
            $grant->from_date->toDateString() >= $today
                ? $grant->delete()
                : $grant->update(['to_date' => Carbon::parse($today)->subDay()->toDateString()]);
        });
    }

    /** The grant's boxes that can still change. @return \Illuminate\Support\Collection<int, Order> */
    private function boxes(OfferGrant $grant, ?string $from = null)
    {
        $q = Order::whereDate('service_date', '>=', max($from ?? '0000-00-00', $grant->from_date->toDateString()))
            ->whereDate('service_date', '<=', $grant->to_date->toDateString())
            ->whereNotIn('status', ['cancelled', 'failed']);

        return $grant->customer_id
            ? $q->where('customer_id', $grant->customer_id)->whereNull('paid_at')->whereNull('bill_id')->get()
            : $q->where('kitchen_id', $grant->kitchen_id)->whereNull('cook_settlement_id')->get();
    }

    /** @return Collection<int, OfferGrant> grants still running or to come */
    public static function current(Customer|Kitchen $who)
    {
        return OfferGrant::with('offer')->where($who instanceof Customer ? 'customer_id' : 'kitchen_id', $who->id)
            ->whereDate('to_date', '>=', now('Asia/Dhaka')->toDateString())->orderBy('from_date')->get();
    }

    /** F217: what an offer does for a cook, in her words: "দাওয়াতের ফি মাফ" / "দাওয়াতের ফিতে ৫০% ছাড়". */
    public static function cookText(?Offer $offer): ?string
    {
        if (! $offer || ! $offer->cook_fee_pct) {
            return null;
        }

        return $offer->cook_fee_pct >= 100 ? 'দাওয়াতের ফি মাফ' : 'দাওয়াতের ফিতে '.Order::banglaDigits((string) $offer->cook_fee_pct).'% ছাড়';
    }

    /** F217: the offer a cook has on a day (given to her for some days), in her words. */
    public static function cookTextOn(Kitchen $kitchen, string $date): ?string
    {
        $grant = OfferGrant::runningOn($date)->where('kitchen_id', $kitchen->id)->with('offer')->latest('id')->first();

        return self::cookText($grant?->offer);
    }

    /**
     * F217: a cook's offers running now or to come, for her pages:
     * "🎁 ১৮ ডিসে – ২৪ ডিসে: দাওয়াতের ফি মাফ".
     *
     * @return list<string>
     */
    public static function cookBanners(Kitchen $kitchen): array
    {
        return self::current($kitchen)->map(function (OfferGrant $g) {
            $text = self::cookText($g->offer);

            return $text ? BnDate::day($g->from_date).' – '.BnDate::day($g->to_date).': '.$text : null;
        })->filter()->values()->all();
    }

    /** F217: what an offer given to a customer for that day lets off a plate (food + delivery), in whole taka. */
    public static function customerOffOn(Customer $customer, string $date, int $foodPaisa, int $deliveryPaisa, int $boxPaisa = 0): int
    {
        $offer = OfferGrant::runningOn($date)->where('customer_id', $customer->id)->with('offer')->latest('id')->first()?->offer;

        return $offer ? $offer->offPerPlate($foodPaisa, $deliveryPaisa, $boxPaisa) : 0;
    }
}
