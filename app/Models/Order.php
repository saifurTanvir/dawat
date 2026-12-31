<?php

namespace App\Models;

use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Services\Delivery\OfficeTrips;
use App\Services\Loyalty\Loyalty;
use App\Services\Money\BoxCost;
use App\Services\Money\CookFees;
use App\Services\Money\Offers;
use App\Services\Money\OpsHeadPay;
use App\Services\Money\PayModes;
use App\Services\Money\ShahidarPay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/** One box for one regular customer on one day and meal (F26). */
class Order extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['delivery_code_hash', 'delivery_code'];

    /** F56: the cook's fees are fixed on each box when it is made or its food changes. */
    protected static function booted(): void
    {
        static::saving(function (Order $order) {
            // F211: an offer on the meal is worked out against the cook's full fee and the real delivery fare.
            if (! $order->exists) {
                Offers::fillFromGrants($order); // F213: an offer the customer or cook has on that day
            }
            $cookFees = ! $order->exists || $order->isDirty(['food_paisa', 'plates', 'payment_method', 'receive', 'kitchen_id', 'offer_id', 'cook_offer_id']);
            if ($cookFees) {
                app(CookFees::class)->stamp($order);
                BoxCost::stamp($order); // F215
            }
            if ($cookFees || $order->isDirty(['delivery_fee_paisa', 'loyalty_paisa'])) {
                Offers::stamp($order, $cookFees && ! $order->cook_settlement_id && $order->kitchen_id);
            }
            // F262: a flat-price customer's box comes to exactly their price.
            PayModes::stamp($order);
            // Owner (30 Dec): 10 loyalty points for a counted meal once it arrives.
            if ($order->isDirty(['status', 'loyalty_no'])) {
                $order->loyalty_points = $order->loyalty_no && $order->status === OrderStatus::Delivered ? Loyalty::POINTS_PER_MEAL : 0;
            }
            // Owner, 3 Dec: the area manager's earning is fixed on the box as it is delivered.
            if ($order->isDirty('status') && $order->status === OrderStatus::Delivered) {
                // F184: the Operation Head's share is stamped around the rider's.
                OpsHeadPay::stamp($order, fn (Order $o) => ShahidarPay::stamp($o));
            }
        });

        // Owner (30 Dec): a new, cancelled or moved box numbers its person's meals again (every 5th is cheaper).
        static::saved(function (Order $order) {
            $counting = fn ($s) => ! in_array($s, [OrderStatus::Cancelled, OrderStatus::Failed], true);
            if ($order->wasRecentlyCreated || $order->wasChanged(['service_date', 'meal_slot', 'customer_id', 'buyer_id'])
                || ($order->wasChanged('status') && $counting($order->status) !== $counting($order->getOriginal('status')))) {
                $owner = Loyalty::ownerId($order);
                DB::afterCommit(fn () => Loyalty::renumber($owner));
            }
        });

        // F179: a box leaving an office trip (cancelled, failed, fewer plates) re-forms the office's trips and estimates.
        static::saved(function (Order $order) {
            $left = $order->wasChanged('status') && in_array($order->getOriginal('status'), [OrderStatus::Booked, OrderStatus::Asking], true)
                && in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Failed], true);
            if ($order->office_drop_id && ($left || ($order->wasChanged('plates') && in_array($order->status, [OrderStatus::Booked, OrderStatus::Asking], true)))) {
                $dropId = $order->office_drop_id;
                DB::afterCommit(function () use ($dropId) {
                    $drop = OfficeDrop::with('company')->find($dropId);
                    if ($drop?->company) {
                        app(OfficeTrips::class)->refresh($drop->company, $drop->service_date->toDateString(), $drop->meal_slot);
                    }
                });
            }
        });

        // QA re-check: the cook already said this meal is ready, so a box made later (a guest, a late pairing)
        // is ready too — otherwise she sees "জানানো হয়েছে" while the area manager sees "রেডি জানাননি".
        static::creating(function (Order $order) {
            if ($order->ready_at || ! $order->kitchen_id || ! $order->service_date || ! $order->meal_slot) {
                return;
            }
            $ready = static::where('kitchen_id', $order->kitchen_id)
                ->whereDate('service_date', $order->service_date)
                ->where('meal_slot', $order->meal_slot)
                ->whereNotNull('ready_at')
                ->latest('ready_at')
                ->first(['ready_at', 'ready_note']);
            if ($ready) {
                $order->ready_at = $ready->ready_at;
                $order->ready_note = $ready->ready_note;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'meal_slot' => MealSlot::class,
            // The customer's own code, shown only to them in the app (SMS carries it too).
            'delivery_code' => 'encrypted',
            'status' => OrderStatus::class,
            'picked_at' => 'datetime',
            'delivered_at' => 'datetime',
            'paid_at' => 'datetime',
            'customer_paid_at' => 'datetime',
            'shahidar_fee_paisa' => 'integer',
            'flat_paisa' => 'integer', // F262
            'ops_head_fee_paisa' => 'integer',
            'dispatched_at' => 'datetime',
            'ask_until' => 'datetime',
            'ready_at' => 'datetime',
        ];
    }

    /** F39: the bill this box was charged on. */
    /** F47: the customer's stars for this box. */
    public function review(): HasOne
    {
        return $this->hasOne(BoxReview::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** Simple cook journey: the payout this box was paid to the cook in. */
    public function shahidarPaySettlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'shahidar_pay_settlement_id');
    }

    /** F222: the hand-over to Dawat this box's cash went in. */
    public function shahidarSettlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'shahidar_settlement_id');
    }

    /** F222: who took this box's cash (rider, Operation Head or admin). */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function cookSettlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'cook_settlement_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** F29: who booked a one-off box from the feed. */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function isOneOff(): bool
    {
        return $this->kind === 'oneoff';
    }

    public function isSelfPickup(): bool
    {
        return $this->receive === 'self';
    }

    /** The person the box is for: a regular customer or a one-off buyer. */
    public function recipient(): User
    {
        return $this->isOneOff() ? $this->buyer : $this->customer->user;
    }

    public function recipientAddress(): ?string
    {
        return $this->isOneOff() ? $this->delivery_address : $this->customer->address;
    }

    public function recipientNote(): ?string
    {
        return $this->isOneOff() ? $this->buyer_note : $this->customer->note;
    }

    /** F186: the rider's hand-over of this box's cash to the Operation Head. */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(CashHandover::class, 'handover_id');
    }

    public function shahidar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shahidar_id');
    }

    public function sticker(): HasOne
    {
        return $this->hasOne(Sticker::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [OrderStatus::Asking, OrderStatus::Booked, OrderStatus::PickedUp]);
    }

    /** F182: what a box costs in SQL — food, delivery and the receiver's share (signed). */
    public const TOTAL_SQL = 'food_paisa + delivery_fee_paisa + receiver_paisa + offer_paisa + box_customer_paisa + flat_paisa'; // F211: + the delivery offer; F215: + the customer's box share

    public function totalPaisa(): int
    {
        return $this->food_paisa + $this->delivery_fee_paisa + (int) $this->receiver_paisa + (int) $this->offer_paisa + (int) $this->box_customer_paisa + (int) $this->flat_paisa; // F262
    }

    /** F217 (owner, 18 Dec): what an offer lets the customer off on this box (≥ 0). */
    public function offerOffPaisa(): int
    {
        return max(0, -(int) $this->offer_paisa);
    }

    /**
     * F217: the price every screen shows for a box — what is paid, and with an offer the price before
     * it (struck through) and how much is let off. Send this wherever a box's price goes out.
     *
     * @return array{total_paisa: int, full_paisa: int, offer_paisa: int, loyalty_paisa: int, loyalty_no: ?int}
     */
    public function priceTag(): array
    {
        $total = $this->totalPaisa();
        $off = $this->offerOffPaisa();

        return ['total_paisa' => $total, 'full_paisa' => $total + $off, 'offer_paisa' => $off, 'loyalty_paisa' => (int) $this->loyalty_paisa, 'loyalty_no' => $this->loyalty_no];
    }

    /** The box code people say on the phone and write on a box: ০৮-৩৭. */
    public function code(): string
    {
        return self::banglaDigits($this->service_date->format('d').'-'.$this->seq);
    }

    public static function banglaDigits(string|int $value): string
    {
        return strtr((string) $value, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }

    /** F68: the office drop this box travels in. */
    /** F184: the Operation Head who set this box's delivery man. */
    public function opsHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ops_head_id');
    }

    public function officeDrop(): BelongsTo
    {
        return $this->belongsTo(OfficeDrop::class);
    }
}
