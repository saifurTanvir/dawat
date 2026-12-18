<?php

namespace App\Services\Money;

use App\Models\MoneyClose;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\BnDate;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** F221: close the day / week / month — freeze the numbers, keep the Excel, tell the admins. */
final class MoneyCloses
{
    /** @return list<array{0: string, 1: string, 2: string}> [kind, from, to] due at this Dhaka moment */
    public static function due(Carbon $now): array
    {
        $d = $now->copy()->timezone('Asia/Dhaka');
        $out = [['day', $d->toDateString(), $d->toDateString()]];
        if ($d->isSaturday()) {
            $out[] = ['week', $d->copy()->subDays(6)->toDateString(), $d->toDateString()];
        }
        if ($d->isLastOfMonth()) {
            $out[] = ['month', $d->copy()->startOfMonth()->toDateString(), $d->toDateString()];
        }

        return $out;
    }

    public function close(string $kind, string $from, string $to, bool $notify = true): MoneyClose
    {
        $r = app(Reconciliation::class)->period($from, $to);
        $dir = 'closes';
        Storage::disk('local')->makeDirectory($dir);
        $name = ReconciliationExport::fileName($kind, $from, $to);
        ReconciliationExport::write($r, Storage::disk('local')->path($dir.'/'.$name));

        // A period closed again (a re-run) keeps the first numbers as "before" for the after-close check.
        $close = MoneyClose::updateOrCreate(['kind' => $kind, 'period_from' => $from, 'period_to' => $to], [
            'totals' => $r['totals'], 'mismatches' => $r['mismatches']->all(), 'file' => $dir.'/'.$name,
        ]);

        if ($notify) {
            $label = MoneyClose::KINDS[$kind].' হিসাব বন্ধ: '.($kind === 'day' ? BnDate::day($from) : BnDate::day($from).' – '.BnDate::day($to));
            $body = $r['totals']['mismatches'] ? Order::banglaDigits($r['totals']['mismatches']).'টা অমিল — খুলে দেখুন' : 'সব মিলেছে। লাভ '.BnDate::taka($r['totals']['profit']);
            User::role(Roles::ADMIN)->get()->each(fn (User $u) => Push::toUser($u, $label, $body, '/admin/taka/reconcile', 'close-'.$close->id));
        }

        return $close;
    }

    /**
     * Boxes of a closed period changed after it was closed: the closed totals beside today's.
     *
     * @return list<array{what: string, before: int, now: int}>
     */
    public function changedSince(MoneyClose $close): array
    {
        $now = app(Reconciliation::class)->period($close->period_from->toDateString(), $close->period_to->toDateString())['totals'];
        $labels = ['customers_owe' => 'গ্রাহকের মোট', 'customers_paid' => 'গ্রাহক দিয়েছেন', 'cooks_earned' => 'গৃহিণীর পাওনা', 'cooks_paid' => 'গৃহিণীকে দেওয়া', 'profit' => 'লাভ'];
        $out = [];
        foreach ($labels as $k => $what) {
            if ((int) ($close->totals[$k] ?? 0) !== (int) ($now[$k] ?? 0)) {
                $out[] = ['what' => $what, 'before' => (int) ($close->totals[$k] ?? 0), 'now' => (int) $now[$k]];
            }
        }

        return $out;
    }
}
