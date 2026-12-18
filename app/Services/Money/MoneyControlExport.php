<?php

namespace App\Services\Money;

use App\Models\MoneyAdjustment;
use App\Models\Order;
use App\Models\Settlement;
use App\Support\MoneyProof;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * F222: the money board as Excel — the boxes as filtered, where each one's money stands, and every
 * hand-over behind them with its channel (cash / bKash / Nagad / bank), its transaction number and
 * links to the receipt photos (they open for the Dawat team only).
 */
final class MoneyControlExport
{
    /** @param  Collection<int, Order>  $orders */
    public static function write(Collection $orders, string $path): string
    {
        $t = fn (int $p) => round($p / 100, 2);
        $w = new Writer;
        $w->openToFile($path);
        $head = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('1E5B3F');
        $add = fn (array $v, ?Style $s = null) => $w->addRow(Row::fromValues($v, $s));

        $w->getCurrentSheet()->setName('বক্স');
        $add(['তারিখ', 'বক্স', 'বেলা', 'গ্রাহক', 'ফোন', 'গৃহিণী', 'রাইডার', 'গ্রাহক দেবেন (৳)', 'অফার ছাড় (৳)', 'গৃহিণী পাবেন (৳)', 'রাইডারের পারিশ্রমিক (৳)',
            'গ্রাহক', 'নগদ কোথায়', 'কে নিলেন', 'দাওয়াতে জমা — চ্যানেল', 'জমার নম্বর', 'গৃহিণী', 'গৃহিণীকে — চ্যানেল', 'গৃহিণীকে দেওয়ার নম্বর', 'পারিশ্রমিক', 'পারিশ্রমিক — চ্যানেল'], $head);
        foreach ($orders as $o) {
            $st = MoneyControl::stages($o);
            $u = $o->recipient();
            $in = $o->shahidarSettlement;
            $out = $o->cookSettlement;
            $pay = $o->shahidarPaySettlement;
            $add([(string) $o->service_date?->toDateString(), $o->code(), $o->meal_slot->label(), $u?->name, $u?->phone, $o->kitchen?->display_name, $o->shahidar?->name,
                $t($o->totalPaisa()), $t($o->offerOffPaisa()), $t(MoneyControl::cookGets($o)), $t((int) $o->shahidar_fee_paisa),
                $st['customer']['label'], $st['cash']['label'], $o->collector?->name,
                $in ? MoneyProof::label($in->method) : '', (string) $in?->trx_ref, $st['cook']['label'],
                $out ? MoneyProof::label($out->method) : '', (string) $out?->trx_ref, $st['rider_pay']['label'], $pay ? MoneyProof::label($pay->method) : '']);
        }

        $ids = $orders->flatMap(fn (Order $o) => [$o->shahidar_settlement_id, $o->cook_settlement_id, $o->shahidar_pay_settlement_id])->filter()->unique();
        $w->addNewSheetAndMakeItCurrent()->setName('লেনদেন');
        $add(['তারিখ', 'কী', 'কার সঙ্গে', 'টাকা (৳)', 'চ্যানেল', 'নম্বর / TrxID', 'রসিদের ছবি', 'নোট', 'কে করলেন'], $head);
        Settlement::with(['kitchen', 'shahidar', 'settler'])->whereIn('id', $ids)->orderBy('id')->get()->each(function (Settlement $s) use ($add, $t) {
            $add([$s->created_at?->timezone('Asia/Dhaka')->format('Y-m-d H:i'), self::kind($s->kind), $s->kitchen?->display_name ?? $s->shahidar?->name,
                $t((int) $s->amount_paisa), MoneyProof::label($s->method), (string) $s->trx_ref, self::links($s->proof), (string) $s->note, $s->settler?->name]);
        });

        $w->addNewSheetAndMakeItCurrent()->setName('সমন্বয়');
        $add(['তারিখ', 'কার', 'কে', 'টাকা (৳, + মানে দাওয়াত দেবে)', 'কেন', 'মিটেছে', 'চ্যানেল', 'নম্বর / TrxID', 'রসিদের ছবি'], $head);
        MoneyAdjustment::whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->each(function (MoneyAdjustment $a) use ($add, $t) {
            $add([$a->created_at?->timezone('Asia/Dhaka')->format('Y-m-d H:i'), MoneyAdjustment::PARTIES[$a->party] ?? $a->party, $a->partyName(),
                $t((int) $a->amount_paisa), $a->reason, $a->settled_at ? $a->settled_at->timezone('Asia/Dhaka')->format('Y-m-d') : 'না',
                $a->method ? MoneyProof::label($a->method) : '', (string) $a->trx_ref, self::links($a->proof)]);
        });

        $w->close();

        return $path;
    }

    private static function kind(?string $k): string
    {
        return match ($k) {
            'shahidar' => 'দাওয়াতে জমা', 'cook', 'kitchen' => 'গৃহিণীকে দেওয়া', 'shahidar_pay' => 'রাইডারের পারিশ্রমিক', 'ops_head_pay' => 'অপারেশন হেডের পারিশ্রমিক',
            default => (string) $k,
        };
    }

    private static function links(?array $proof): string
    {
        return collect($proof ?? [])->map(fn ($p) => route('money-proof', ['path' => $p]))->implode("\n");
    }
}
