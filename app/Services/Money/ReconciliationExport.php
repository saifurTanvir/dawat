<?php

namespace App\Services\Money;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/** F221: the period's money as an Excel file — one sheet per part, amounts in taka. */
final class ReconciliationExport
{
    /** @param  array<string, mixed>  $r  Reconciliation::period() */
    public static function write(array $r, string $path): string
    {
        $t = fn (int $p) => round($p / 100, 2);
        $w = new Writer;
        $w->openToFile($path);
        $head = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('1E5B3F');
        $bold = (new Style)->setFontBold();
        $add = fn (array $v, ?Style $s = null) => $w->addRow(Row::fromValues($v, $s));

        $w->getCurrentSheet()->setName('সারাংশ');
        $add(['দাওয়াত — হিসাব মেলানো', $r['from'].' থেকে '.$r['to']], $bold);
        $add([]);
        $p = $r['profit'];
        foreach ([
            ['বক্স', $r['totals']['boxes']], ['প্লেট', $r['totals']['plates']],
            ['গ্রাহকের মোট (৳)', $t($r['totals']['customers_owe'])], ['গ্রাহক দিয়েছেন (৳)', $t($r['totals']['customers_paid'])],
            ['গৃহিণীদের পাওনা হয়েছে (৳)', $t($r['totals']['cooks_earned'])], ['গৃহিণীদের দেওয়া হয়েছে (৳)', $t($r['totals']['cooks_paid'])],
            ['রাইডারদের তোলা নগদ (৳)', $t($r['totals']['riders_cash'])], ['রাইডারদের হাতে এখনো (৳)', $t($r['totals']['riders_held'])],
            [], ['লাভ', ''],
            ['দাওয়াতের ফি (৳)', $t($p['dawat_fee'])], ['ডেলিভারির টাকা (৳)', $t($p['delivery_in'])], ['অফারে ছাড় (৳)', -$t($p['offers'])],
            ['রিসিভারের ছাড় (৳)', -$t($p['receiver'])], ['রাইডারের পারিশ্রমিক (৳)', -$t($p['rider_pay'])], ['অপারেশন হেডের পারিশ্রমিক (৳)', -$t($p['ops_pay'])],
            ['কাজের লাভ (৳)', $t($p['gross'])], ['হাতে লেখা খরচ (৳)', -$t($p['expenses'])], ['নিট লাভ (৳)', $t($p['net'])],
            [], ['অমিল', $r['totals']['mismatches']],
        ] as $row) {
            $add($row);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('বক্স');
        $add(['তারিখ', 'বক্স', 'বেলা', 'গ্রাহক', 'গৃহিণী', 'রাইডার', 'প্লেট', 'অবস্থা', 'গ্রাহক দেবেন', 'খাবার', 'ডেলিভারি', 'বক্সের ভাগ (গ্রাহক)', 'অফার ছাড়', 'রিসিভার', 'গৃহিণী পাবেন', 'দাওয়াতের ফি', 'ফি মাফ', 'গৃহিণীর ডেলিভারি ভাগ', 'বক্সের ভাগ (গৃহিণী)', 'রাইডারের পারিশ্রমিক', 'অপারেশন হেডের পারিশ্রমিক', 'দাওয়াতের থাকে', 'গ্রাহকের টাকা', 'গৃহিণীর টাকা'], $head);
        foreach ($r['boxes'] as $o) {
            $b = Reconciliation::boxRow($o);
            $add([$b['date'], $b['code'], $b['meal'], $b['customer'], $b['cook'], $b['rider'], $b['plates'], $b['status'],
                $t($b['customer_pays']), $t($b['food']), $t($b['delivery']), $t($b['box_customer']), $t($b['offer']), $t($b['receiver']),
                $t($b['cook_gets']), $t($b['dawat_fee']), $t($b['cook_offer']), $t($b['cook_delivery']), $t($b['box_cook']),
                $t($b['rider_pay']), $t($b['ops_pay']), $t($b['dawat_keeps']), $b['paid'], $b['cook_paid']]);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('গ্রাহক');
        $add(['গ্রাহক', 'ফোন', 'টাকা দেন', 'বক্স', 'মোট', 'অফার ছাড়', 'দিয়েছেন', 'বিলে', 'বাকি'], $head);
        foreach ($r['customers'] as $c) {
            $add([$c['name'], $c['phone'], $c['billing'], $c['boxes'], $t($c['amount']), $t($c['offer']), $t($c['paid']), $t($c['on_bill']), $t($c['due'])]);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('গৃহিণী');
        $add(['গৃহিণী', 'ফোন', 'টাকা নেন', 'পরের টাকার দিন', 'বক্স', 'খাবারের দাম', 'দাওয়াতের ফি', 'ফি মাফ', 'ডেলিভারি ভাগ', 'বক্সের ভাগ', 'পাবেন', 'পেয়েছেন', 'বাকি'], $head);
        foreach ($r['cooks'] as $c) {
            $add([$c['name'], $c['phone'], $c['pay'], $c['next'], $c['boxes'], $t($c['food']), $t($c['fee']), $t($c['cook_offer']), $t($c['delivery']), $t($c['box']), $t($c['earned']), $t($c['paid']), $t($c['due'])]);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('রাইডার');
        $add(['রাইডার', 'ফোন', 'বক্স', 'নগদ তুলেছেন', 'জমা দিয়েছেন', 'হাতে এখন', 'পারিশ্রমিক হয়েছে', 'পারিশ্রমিক পেয়েছেন'], $head);
        foreach ($r['riders'] as $x) {
            $add([$x['name'], $x['phone'], $x['boxes'], $t($x['collected']), $t($x['handed']), $t($x['held']), $t($x['pay_earned']), $t($x['pay_paid'])]);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('ক্যাশবাক্স');
        $add(['', 'শুরুতে', 'এলো', 'গেল', 'শেষে'], $head);
        foreach (['cash' => 'নগদ', 'bkash' => 'বিকাশ'] as $k => $label) {
            $m = $r['cash']['methods'][$k];
            $add([$label, $t($m['open']), $t($m['in']), $t($m['out']), $t($m['close'])]);
        }
        $add([]);
        $add(['কখন', 'কী', 'কে/নোট', 'মাধ্যম', 'এলো', 'গেল'], $head);
        foreach ($r['cash']['lines'] as $l) {
            $add([$l['at']->timezone('Asia/Dhaka')->format('Y-m-d H:i'), $l['what'], $l['who'], $l['method'] === 'bkash' ? 'বিকাশ' : 'নগদ', $t($l['in']), $t($l['out'])]);
        }

        $w->addNewSheetAndMakeItCurrent()->setName('অমিল');
        $add(['কী', 'বিস্তারিত'], $head);
        foreach ($r['mismatches'] as $m) {
            $add([$m['what'], $m['detail']]);
        }
        if ($r['mismatches']->isEmpty()) {
            $add(['সব মিলেছে', '']);
        }
        $w->close();

        return $path;
    }

    /** ASCII dates in file names. */
    public static function fileName(string $kind, string $from, string $to): string
    {
        return 'dawat-hisab-'.$kind.'-'.$from.($from !== $to ? '_'.$to : '').'.xlsx';
    }
}
