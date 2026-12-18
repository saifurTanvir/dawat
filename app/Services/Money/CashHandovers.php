<?php

namespace App\Services\Money;

use App\Models\CashHandover;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\BnDate;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * F186 (owner, 11 Dec): the cash a rider collects goes to the Operation Head, and from
 * her to Dawat. The giver says "দিলাম", the one who got it says "বুঝে পেয়েছি" — until then
 * the money is still the giver's. An admin can still take a rider's cash directly.
 */
class CashHandovers
{
    public const HEAD_ROLE = 'Operation Head';

    /** Cash boxes not yet with Dawat that this person holds now. */
    public static function heldQuery(User $u): Builder
    {
        return Order::query()->whereNotNull('paid_at')->whereNull('shahidar_settlement_id')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('collected_by', $u->id)
                    ->where(fn (Builder $q) => $q->whereNull('handover_id')->orWhereHas('handover', fn (Builder $h) => $h->whereNull('confirmed_at'))))
                ->orWhereHas('handover', fn (Builder $h) => $h->whereNotNull('confirmed_at')->where('to_user_id', $u->id)));
    }

    public static function held(User $u): int
    {
        return (int) self::heldQuery($u)->sum(DB::raw(Order::TOTAL_SQL));
    }

    /** Who holds a box's cash now: the rider, or the Operation Head once she confirmed. */
    public static function holderOf(Order $o): ?int
    {
        return $o->handover?->confirmed_at ? $o->handover->to_user_id : $o->collected_by;
    }

    /** @return Collection<int, User> */
    public static function heads(): Collection
    {
        return Role::where('name', self::HEAD_ROLE)->exists() ? User::role(self::HEAD_ROLE)->where('status', 'active')->orderBy('id')->get() : collect();
    }

    /** The Operation Head a rider gives his cash to: the one who set most of his trips, else the first. */
    public static function headFor(User $rider): ?User
    {
        $heads = self::heads();
        $id = Order::where('shahidar_id', $rider->id)->whereNotNull('ops_head_id')->latest('id')->value('ops_head_id');

        return $heads->firstWhere('id', $id) ?? $heads->first();
    }

    /** Rider: "অপারেশন হেডকে ৳… দিলাম" — all his cash not yet given. */
    public function give(User $rider, ?string $note = null): CashHandover
    {
        $head = self::headFor($rider) ?? throw ValidationException::withMessages(['head' => 'কোনো অপারেশন হেড নেই — টাকা সরাসরি দাওয়াতে দিন।']);

        $h = DB::transaction(function () use ($rider, $head, $note) {
            $orders = Order::whereNotNull('paid_at')->whereNull('shahidar_settlement_id')->where('collected_by', $rider->id)
                ->whereNull('handover_id')->lockForUpdate()->get();
            if ($orders->isEmpty()) {
                throw ValidationException::withMessages(['handover' => 'দেওয়ার মতো টাকা নেই।']);
            }
            $h = CashHandover::create(['from_user_id' => $rider->id, 'to_user_id' => $head->id, 'note' => $note,
                'amount_paisa' => (int) $orders->sum(fn (Order $o) => $o->totalPaisa()), 'orders_count' => $orders->count()]);
            Order::whereKey($orders->modelKeys())->update(['handover_id' => $h->id]);

            return $h;
        });
        Push::toUser($head, $rider->name.' '.BnDate::taka($h->amount_paisa).' দিলেন — বুঝে নিন',
            'টাকা গুনে "বুঝে পেয়েছি" চাপুন। না পেলে "পাইনি"।', '/admin/ops-cash', 'cash-'.$h->id);

        return $h;
    }

    /** Operation Head: "বুঝে পেয়েছি" (the money is hers now) or "পাইনি" (it goes back to the rider). */
    public function answer(CashHandover $h, User $by, bool $got, ?string $note = null): CashHandover
    {
        if (! $h->isOpen() || $h->to_user_id === null || ($h->to_user_id !== $by->id && ! $by->isAdmin())) {
            throw ValidationException::withMessages(['handover' => 'এই টাকা আপনার বুঝে নেওয়ার নয়, বা আগেই হয়ে গেছে।']);
        }
        DB::transaction(function () use ($h, $by, $got, $note) {
            if ($got) {
                $h->forceFill(['confirmed_at' => now(), 'confirmed_by' => $by->id])->save();
            } else {
                $h->forceFill(['rejected_at' => now(), 'confirmed_by' => $by->id, 'reject_note' => $note])->save();
                Order::where('handover_id', $h->id)->update(['handover_id' => null]);
            }
        });
        $taka = BnDate::taka($h->amount_paisa);
        Push::toUser($h->from_user_id, $got ? $by->name.' '.$taka.' বুঝে পেয়েছেন ✅' : $by->name.' বলছেন '.$taka.' পাননি',
            $got ? 'এই টাকা এখন আর আপনার হাতে ধরা হবে না।' : 'ফোন করে মিলিয়ে নিন'.($note ? ': '.$note : '।').' টাকাটা এখনো আপনার হাতে ধরা আছে।', '/shahidar/cash', 'cash-'.$h->id);

        return $h->fresh();
    }

    /** Operation Head: "দাওয়াতকে ৳… দিলাম" — the admins are told; one of them confirms on "টাকার হিসাব". */
    public function giveToDawat(User $head, ?string $note = null): CashHandover
    {
        $amount = self::held($head);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['handover' => 'দেওয়ার মতো টাকা নেই।']);
        }
        $h = CashHandover::create(['from_user_id' => $head->id, 'to_user_id' => null, 'amount_paisa' => $amount,
            'orders_count' => self::heldQuery($head)->count(), 'note' => $note]);
        User::role(Roles::ADMIN)->pluck('id')->each(fn ($id) => Push::toUser($id, $head->name.' দাওয়াতকে '.BnDate::taka($amount).' দিলেন',
            'গুনে "টাকার হিসাব" পাতায় "টাকা বুঝে পেয়েছি" চাপুন।', '/admin/taka/money', 'cash-'.$h->id));

        return $h;
    }

    /** What the rider has said he gave and the head has not answered yet. */
    public static function waitingFrom(User $rider): Collection
    {
        return CashHandover::where('from_user_id', $rider->id)->whereNull('confirmed_at')->whereNull('rejected_at')->with('to')->latest('id')->get();
    }
}
