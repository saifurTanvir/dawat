<?php

namespace App\Support;

use App\Models\BillPayment;
use App\Models\CashEntry;
use App\Models\Order;
use App\Models\Settlement;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;

/**
 * F222 (owner, 19 Dec): the channel money went by, its transaction number and receipt photos —
 * one set of form fields for every place the admin records money, and one way to save them.
 */
final class MoneyProof
{
    public const CHANNELS = [
        'cash' => 'ক্যাশ (হাতে হাতে)',
        'bkash' => 'বিকাশ',
        'nagad' => 'Nagad',
        'rocket' => 'রকেট',
        'bank' => 'ব্যাংক',
    ];

    public const DIR = 'money-proofs';

    public static function label(?string $channel): string
    {
        return self::CHANNELS[$channel ?? 'cash'] ?? (string) $channel;
    }

    /** @return list<Component|Field> */
    public static function fields(string $methodField = 'method', string $default = 'cash'): array
    {
        return [
            Select::make($methodField)->label('কোন চ্যানেলে')->options(self::CHANNELS)->default($default)->required()->native(false)->live(),
            TextInput::make('trx_ref')->label('লেনদেনের নম্বর (TrxID / রেফারেন্স / রশিদ নম্বর)')->maxLength(80)
                ->required(fn ($get) => ($get($methodField) ?? 'cash') !== 'cash')
                ->helperText(fn ($get, $state) => filled($state) && self::seen((string) $state) ? '⚠️ এই নম্বর আগেও লেখা হয়েছে — দুবার লিখছেন না তো?' : null)
                ->live(onBlur: true),
            FileUpload::make('proof')->label('রশিদ/স্ক্রিনশটের ছবি (ইচ্ছা হলে)')->image()->multiple()->maxFiles(3)->maxSize(4096)
                ->disk('local')->directory(self::DIR)->visibility('private'),
        ];
    }

    /** Write the channel, number and photos onto the money record. */
    public static function save(Model $record, array $data, string $methodField = 'method'): void
    {
        $record->forceFill([
            'method' => array_key_exists($m = (string) ($data[$methodField] ?? 'cash'), self::CHANNELS) ? $m : 'cash',
            'trx_ref' => filled($data['trx_ref'] ?? null) ? trim((string) $data['trx_ref']) : null,
            'proof' => array_values(array_filter((array) ($data['proof'] ?? []))) ?: null,
        ])->save();
    }

    /** Has this transaction number been written before (anywhere)? */
    public static function seen(string $ref): bool
    {
        $ref = trim($ref);

        return $ref !== '' && (Settlement::where('trx_ref', $ref)->exists() || BillPayment::where('trx_ref', $ref)->exists() || CashEntry::where('trx_ref', $ref)->exists());
    }

    /** "বিকাশ · TrxID ABC123 · ২টা ছবি" */
    public static function summary(?Model $record): string
    {
        if (! $record) {
            return '';
        }
        $parts = [self::label($record->method ?? 'cash')];
        if (filled($record->trx_ref ?? null)) {
            $parts[] = 'নম্বর '.$record->trx_ref;
        }
        $n = count((array) ($record->proof ?? []));
        if ($n) {
            $parts[] = Order::banglaDigits((string) $n).'টা ছবি';
        }

        return implode(' · ', $parts);
    }
}
