<?php

namespace App\Support;

use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Owner (30 Dec, New Year campaign): the work lists start fresh — "যোগাযোগ করতে হবে", "কথা হয়েছে, সিস্টেমে যোগ বাকি",
 * "আজকের ফলো-আপ", "পিন যাচাই বাকি" and the regular customers open on what came from this day on.
 * The older ones are not gone: clear the filter and they are there.
 */
final class FreshStart
{
    public static function since(): Carbon
    {
        return Carbon::parse((string) config('dawat.fresh_start', '2026-12-30 00:00:00'), 'Asia/Dhaka');
    }

    public static function label(): string
    {
        return BnDate::day(self::since()).' থেকে';
    }

    /** "আজ থেকে আসা" — on when the list opens; off shows the older ones, empty shows all. */
    public static function filter(string $column = 'created_at', ?callable $orAlso = null, ?string $label = null): TernaryFilter
    {
        $since = fn () => self::since()->utc();
        // (not ->when($orAlso, …): when() would call a closure value on the query itself)
        $fresh = fn (Builder $q) => $q->where(function (Builder $w) use ($q, $column, $since, $orAlso) {
            $w->where($q->qualifyColumn($column), '>=', $since());
            if ($orAlso) {
                $w->orWhere(fn (Builder $o) => $orAlso($o));
            }
        });

        return TernaryFilter::make('fresh')
            ->label($label ?? 'নতুনগুলো ('.self::label().')')
            ->placeholder('সব, পুরনোসহ')->trueLabel('শুধু নতুনগুলো')->falseLabel('শুধু পুরনোগুলো')
            ->default(true)
            ->queries(
                true: fn (Builder $query) => $fresh($query),
                false: fn (Builder $query) => $query->whereNot(fn (Builder $w) => $fresh($w)),
                blank: fn (Builder $query) => $query,
            );
    }
}
