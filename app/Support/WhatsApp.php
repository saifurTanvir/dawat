<?php

namespace App\Support;

/**
 * WhatsApp chat links that open the app itself (owner, 1 Dec: wa.me sometimes
 * stopped on a web page even when the cook had WhatsApp).
 *
 * The number is always cleaned first (+88, spaces, dashes, Bangla digits all
 * become 8801XXXXXXXXX). On a phone the link is whatsapp://send, which goes
 * straight into the app; on a computer it is the api.whatsapp.com page, which
 * offers WhatsApp Desktop or WhatsApp Web.
 */
final class WhatsApp
{
    public static function url(?string $phone, ?string $text = null, ?bool $onPhone = null): ?string
    {
        $number = self::number($phone);
        if ($number === null) {
            return null;
        }
        $query = 'phone='.$number.($text !== null && $text !== '' ? '&text='.rawurlencode($text) : '');

        return ($onPhone ?? self::onPhone() ? 'whatsapp://send?' : 'https://api.whatsapp.com/send?').$query;
    }

    /** 8801XXXXXXXXX, whatever way the number was written; null if there is no number. */
    public static function number(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $normalized = PhoneNumber::normalize($phone);
        if ($normalized !== null) {
            return PhoneNumber::international($normalized);
        }
        $digits = preg_replace('/\D+/', '', strtr($phone, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));
        if ($digits === '') {
            return null;
        }

        return str_starts_with($digits, '0') ? '88'.$digits : $digits;
    }

    /** Whether the current request comes from a phone or tablet. */
    public static function onPhone(): bool
    {
        $agent = app()->runningInConsole() && ! app()->runningUnitTests() ? '' : (string) request()->userAgent();

        return (bool) preg_match('/Android|iPhone|iPad|iPod|Mobile/i', $agent);
    }

    /** Open in a new tab only on a computer; on a phone the app takes over and a new tab would stay blank. */
    public static function newTab(): bool
    {
        return ! self::onPhone();
    }

    /** target/rel attributes for a hand-written <a>. */
    public static function targetAttr(): string
    {
        return self::newTab() ? ' target="_blank" rel="noopener"' : '';
    }
}
