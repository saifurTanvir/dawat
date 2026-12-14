<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\BotFact;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * F192 (owner, 14 Dec): how people reach Dawat — phone, WhatsApp, email, Facebook —
 * kept by admins in the panel ("যোগাযোগের তথ্য"), so changing them needs no deploy.
 * Falls back to config('dawat.contact') until an admin saves something.
 * The website, the app, the login help and the bot all read from here.
 */
final class Contact
{
    public const KEY = 'contact';

    public const LABELS = [
        'phone' => 'ফোন নম্বর',
        'whatsapp' => 'হোয়াটসঅ্যাপ নম্বর',
        'email' => 'ইমেইল',
        'facebook_page_url' => 'ফেসবুক পেজের লিংক',
        'facebook_url' => 'ফেসবুক গ্রুপের লিংক',
    ];

    /** @return array{phone: string, whatsapp: string, email: string, facebook_page_url: string, facebook_url: string} */
    public static function all(): array
    {
        $saved = AppSetting::get(self::KEY);
        $pick = fn (string $k) => filled($saved[$k] ?? null) ? (string) $saved[$k] : (string) config('dawat.contact.'.$k);
        $phone = $pick('phone');

        return [
            'phone' => $phone,
            // Empty WhatsApp = the same number as the phone.
            'whatsapp' => filled($saved['whatsapp'] ?? null) ? (string) $saved['whatsapp'] : $phone,
            'email' => $pick('email'),
            'facebook_page_url' => $pick('facebook_page_url'),
            'facebook_url' => $pick('facebook_url'),
        ];
    }

    public static function phone(): string
    {
        return self::all()['phone'];
    }

    public static function phoneBangla(): string
    {
        return Order::banglaDigits(self::phone());
    }

    public static function phoneIntl(): string
    {
        return '+'.PhoneNumber::international(self::phone());
    }

    public static function whatsapp(): string
    {
        return self::all()['whatsapp'];
    }

    public static function whatsappUrl(?string $text = null): string
    {
        $url = 'https://wa.me/'.PhoneNumber::international(self::whatsapp());

        return $text ? $url.'?text='.rawurlencode($text) : $url;
    }

    public static function email(): string
    {
        return self::all()['email'];
    }

    public static function facebookPage(): string
    {
        return self::all()['facebook_page_url'];
    }

    public static function facebookGroup(): string
    {
        return self::all()['facebook_url'];
    }

    /** What the Vue app needs (window.DAWAT_CONTACT). */
    public static function forJs(): array
    {
        return [
            'phone' => self::phone(),
            'phoneIntl' => self::phoneIntl(),
            'whatsapp' => self::whatsappUrl('আসসালামু আলাইকুম, দাওয়াত সম্পর্কে জানতে চাই।'),
            'email' => self::email(),
            'facebook' => self::facebookGroup(),
            'facebookPage' => self::facebookPage(),
        ];
    }

    /** Words the bot's facts may use, so a new number needs no new fact. */
    public static function botTokens(): array
    {
        $c = self::all();

        return [
            '{{contact_phone}}' => $c['phone'],
            '{{contact_whatsapp}}' => $c['whatsapp'],
            '{{contact_email}}' => $c['email'],
        ];
    }

    /**
     * Saves what an admin typed. Phones are normalised; an empty WhatsApp means "same as phone".
     *
     * @return list<string> Bangla errors; empty when saved
     */
    public static function save(array $data, ?User $by = null): array
    {
        $errors = [];
        $phone = PhoneNumber::normalize($data['phone'] ?? null);
        if (! $phone) {
            $errors[] = 'ফোন নম্বর ঠিক নেই (01XXXXXXXXX)।';
        }
        $whatsapp = null;
        if (filled($data['whatsapp'] ?? null)) {
            $whatsapp = PhoneNumber::normalize($data['whatsapp']);
            if (! $whatsapp) {
                $errors[] = 'হোয়াটসঅ্যাপ নম্বর ঠিক নেই (01XXXXXXXXX)।';
            }
        }
        $email = trim((string) ($data['email'] ?? ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'ইমেইল ঠিক নেই।';
        }
        $urls = [];
        foreach (['facebook_page_url', 'facebook_url'] as $k) {
            $u = trim((string) ($data[$k] ?? ''));
            if ($u !== '' && (! filter_var($u, FILTER_VALIDATE_URL) || ! str_starts_with($u, 'https://'))) {
                $errors[] = self::LABELS[$k].' https:// দিয়ে শুরু হওয়া পুরো লিংক দিন।';
            }
            $urls[$k] = $u;
        }
        if ($errors !== []) {
            return $errors;
        }

        AppSetting::put(self::KEY, [
            'phone' => $phone,
            'whatsapp' => $whatsapp && $whatsapp !== $phone ? $whatsapp : null,
            'email' => mb_strtolower($email),
            ...$urls,
        ], $by);
        Cache::forget(BotFact::CACHE);

        return [];
    }
}
