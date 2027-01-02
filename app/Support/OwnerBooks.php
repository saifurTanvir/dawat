<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Order;
use App\Models\OwnerBookBudget;
use App\Models\OwnerBookEntry;
use App\Models\User;
use App\Services\Admin\StaffView;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * F267 (owner, 2 Jan 2027): the owner's own income-expense book, once a Google Sheet ("হিসাব খাতা").
 * Only he sees it: the one account whose email is config('dawat.owner_books_email'), pinned by id
 * when this shipped, so another admin cannot open it by taking that email later. Not other admins,
 * not anyone opening the panel as a staff member.
 */
final class OwnerBooks
{
    public const SETTING = 'owner_books';

    public static function email(): string
    {
        return strtolower(trim((string) config('dawat.owner_books_email')));
    }

    /** Remember which account is the owner's: the one with his email right now. */
    public static function pin(): ?int
    {
        $email = self::email();
        $user = $email === '' ? null : User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            return null;
        }
        AppSetting::put(self::SETTING, ['user_id' => $user->id]);

        return $user->id;
    }

    public static function allows(?User $user = null): bool
    {
        $user ??= auth()->user();
        if (! $user instanceof User || $user->isBlocked() || StaffView::current() !== null) {
            return false;
        }
        $pinned = AppSetting::get(self::SETTING)['user_id'] ?? null;

        return $pinned !== null && (int) $pinned === $user->id
            && self::email() !== '' && strtolower(trim((string) $user->email)) === self::email();
    }

    /** Taka as typed, in Bangla or English digits, with commas → paisa. */
    public static function paisa(string|int|float|null $taka): ?int
    {
        $s = strtr(trim((string) $taka), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $s = str_replace([',', '৳', ' ', 'Tk', 'tk', 'টাকা'], '', $s);
        if ($s === '' || ! is_numeric($s)) {
            return null;
        }

        return (int) round(((float) $s) * 100);
    }

    /** "আয়" written with য + ় or with য়. */
    private static function bn(string $s): string
    {
        return trim(str_replace("\u{09AF}\u{09BC}", "\u{09DF}", $s));
    }

    public static function type(string $s): ?string
    {
        $s = self::bn($s);

        return match (true) {
            in_array($s, [self::bn('খরচ'), 'expense', 'Expense', 'ব্যয়', self::bn('ব্যয়')], true) => 'expense',
            in_array($s, [self::bn('আয়'), 'income', 'Income'], true) => 'income',
            default => null,
        };
    }

    public static function date(string $s): ?string
    {
        $s = trim($s);
        foreach (['d-M-Y', 'Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'j-M-Y', 'd M Y'] as $f) {
            try {
                $d = Carbon::createFromFormat('!'.$f, $s, 'Asia/Dhaka');
            } catch (\Throwable) {
                continue;
            }
            if ($d && $d->format($f) === $s) {
                return $d->toDateString();
            }
        }

        return null;
    }

    /**
     * Rows copied from the sheet (তারিখ, ধরন, খাত, বিবরণ, টাকা, নোট — tab or comma apart).
     * A row already in the book is not added twice, so the same paste can be run again.
     *
     * @return array{added: int, same: int, skipped: array<int, int>}
     */
    public static function paste(string $text): array
    {
        $added = 0;
        $same = 0;
        $skipped = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map('trim', str_contains($line, "\t") ? explode("\t", $line) : str_getcsv($line));
            [$on, $type, $category, $description, $taka, $note] = array_pad($cells, 6, '');
            $row = ['on' => self::date($on), 'type' => self::type($type), 'category' => mb_substr(self::bn($category), 0, 60),
                'description' => mb_substr(self::bn($description), 0, 200), 'amount_paisa' => self::paisa($taka)];
            if (! $row['on'] || ! $row['type'] || $row['category'] === '' || $row['amount_paisa'] === null) {
                if ($i > 0 || self::date($on) !== null) { // the heading row is not a mistake
                    $skipped[] = $i + 1;
                }

                continue;
            }
            $entry = OwnerBookEntry::firstOrNew($row);
            if ($entry->exists) {
                $same++;

                continue;
            }
            $entry->note = $note === '' ? null : mb_substr(self::bn($note), 0, 300);
            $entry->save();
            $added++;
        }

        return ['added' => $added, 'same' => $same, 'skipped' => $skipped];
    }

    /**
     * Everything the page shows above the list.
     *
     * @return array{income: int, expense: int, balance: int, categories: Collection, months: Collection, budget: array}
     */
    public static function summary(): array
    {
        $rows = OwnerBookEntry::query()->get(['on', 'type', 'category', 'amount_paisa']);
        $income = (int) $rows->where('type', 'income')->sum('amount_paisa');
        $expense = (int) $rows->where('type', 'expense')->sum('amount_paisa');

        $categories = $rows->where('type', 'expense')->groupBy('category')
            ->map(fn (Collection $g) => (int) $g->sum('amount_paisa'))->sortDesc();

        $months = $rows->groupBy(fn ($r) => $r->on->format('Y-m'))->sortKeys()
            ->map(fn (Collection $g, string $ym) => [
                'month' => $ym,
                'income' => (int) $g->where('type', 'income')->sum('amount_paisa'),
                'expense' => (int) $g->where('type', 'expense')->sum('amount_paisa'),
            ])->values();

        return ['income' => $income, 'expense' => $expense, 'balance' => $income - $expense,
            'categories' => $categories, 'months' => $months, 'budget' => self::budget($rows)];
    }

    /**
     * Plan against what was spent, month by month.
     *
     * @return array{months: array<int, string>, categories: array<int, string>, plan: array, spent: array}
     */
    public static function budget(?Collection $rows = null): array
    {
        $rows ??= OwnerBookEntry::query()->get(['on', 'type', 'category', 'amount_paisa']);
        $plans = OwnerBookBudget::query()->get();
        $months = $plans->toBase()->map(fn ($b) => $b->month->format('Y-m'))
            ->push(now('Asia/Dhaka')->format('Y-m'))->unique()->sort()->values()->all();

        $plan = [];
        foreach ($plans as $b) {
            $plan[$b->category][$b->month->format('Y-m')] = $b->amount_paisa;
        }
        $spent = [];
        foreach ($rows->where('type', 'expense') as $r) {
            $ym = $r->on->format('Y-m');
            if (in_array($ym, $months, true)) {
                $spent[$r->category][$ym] = ($spent[$r->category][$ym] ?? 0) + $r->amount_paisa;
            }
        }
        $categories = collect(array_keys($plan))->merge(array_keys($spent))->unique()->values()->all();

        return ['months' => $months, 'categories' => $categories, 'plan' => $plan, 'spent' => $spent];
    }

    /** Set (or clear, with null) one month's plan for one category. */
    public static function plan(string $month, string $category, ?int $paisa): void
    {
        $month = Carbon::createFromFormat('!Y-m', $month, 'Asia/Dhaka')->startOfMonth()->toDateString();
        $category = mb_substr(self::bn($category), 0, 60);
        if ($paisa === null) {
            OwnerBookBudget::where('month', $month)->where('category', $category)->delete();

            return;
        }
        OwnerBookBudget::updateOrCreate(['month' => $month, 'category' => $category], ['amount_paisa' => $paisa]);
    }

    /** Categories already used, for the entry form. @return array<int, string> */
    public static function categoryNames(): array
    {
        return OwnerBookEntry::query()->distinct()->orderBy('category')->pluck('category')->toBase()
            ->merge(OwnerBookBudget::query()->distinct()->pluck('category'))->unique()->sort()->values()->all();
    }

    public static function monthName(string $ym): string
    {
        $names = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
        [$y, $m] = explode('-', $ym);

        return $names[(int) $m - 1].' '.Order::banglaDigits($y);
    }
}
