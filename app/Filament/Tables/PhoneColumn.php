<?php

namespace App\Filament\Tables;

use App\Support\ContactHours;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;

/**
 * A phone number in an admin list that opens "সরাসরি কল / WhatsApp" right there,
 * so the owner doesn't have to open the record to call (owner's request, 1 Dec).
 */
class PhoneColumn
{
    public static function make(string $name = 'phone', string $label = 'ফোন'): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->searchable()
            ->color('primary')
            ->icon('heroicon-m-phone')
            ->tooltip('চাপ দিলে কল বা WhatsApp')
            ->action(
                Action::make('contact_'.str_replace('.', '_', $name))
                    ->modalHeading(fn ($record) => (string) data_get($record, $name))
                    ->modalWidth('sm')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('বন্ধ')
                    ->modalContent(fn ($record) => static::buttons(data_get($record, $name)))
            );
    }

    public static function buttons(?string $phone): ?HtmlString
    {
        if (! $phone) {
            return null;
        }
        $btn = 'display:flex;align-items:center;justify-content:center;gap:.5rem;font-weight:700;font-size:1.05rem;padding:.85rem 1rem;border-radius:.6rem;text-decoration:none;color:#fff';

        return new HtmlString(
            '<div style="display:flex;flex-direction:column;gap:.75rem">'
            .'<a href="tel:+'.e(PhoneNumber::international($phone)).'" style="'.$btn.';background:#15803d">📞 সরাসরি কল</a>'
            .'<a href="'.e(ContactHours::whatsappUrl($phone)).'" target="_blank" rel="noopener" style="'.$btn.';background:#16a34a">💬 WhatsApp</a>'
            .'</div>'
        );
    }
}
