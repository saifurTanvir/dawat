<?php

namespace App\Services\Otp;

use App\Models\Order;
use App\Services\Settings\Cutoffs;

/** Why a code is being sent; gateways word the SMS accordingly. */
enum OtpPurpose: string
{
    case Login = 'login';
    case ContactNumber = 'contact_number';
    /** F26: today's box is booked; $code is the 4-digit delivery code. */
    case OrderBooked = 'order_booked';
    /** F30: today's price is above the customer's limit; asks yes/no. */
    case PriceAsk = 'price_ask';
    /** F29: a feed buyer booked plates to collect from the cook. */
    case OneOffSelf = 'oneoff_self';
    /** F29: tells the cook about a new one-off order. */
    case CookNewOrder = 'cook_new_order';
    /** A regular customer was paired after the cook posted: one of her plates is now booked for him. */
    case CookLateBooking = 'cook_late_booking';
    /** F29: the cook could not give a one-off order. */
    case OrderDeclined = 'order_declined';
    /** F26: the paired cook is not cooking this meal today. */
    case CookOff = 'cook_off';
    /** F68: today's office drop; $code is told to the shahidar at handover. */
    case OfficeDrop = 'office_drop';
    /** F95: the area manager is coming to the cook for an office's boxes; $code is unused. */
    case RoundComing = 'round_coming';
    /** F110: the area manager is bringing the empty boxes back (and her money); $code is unused. */
    case RoundReturn = 'round_return';
    /** A customer the team added in admin learns who Dawat is and where to look; $code is unused. */
    case CustomerWelcome = 'customer_welcome';

    /**
     * The SMS text, in Bangla.
     *
     * @param  array{kitchen?: string, slot?: string, title?: string, plates?: string, total?: string, box?: string}  $context
     */
    public function message(string $code, array $context = []): string
    {
        return match ($this) {
            self::Login => ($context['retry'] ?? false)
                ? "আপনার Dawat কোড {$code} — dawat.cloud। কাউকে বলবেন না।"
                : "দাওয়াত লগইন কোড: {$code}। কাউকে এই কোড দেবেন না।",
            self::ContactNumber => sprintf(
                'দাওয়াত: "%s" আপনার নম্বরটি ক্রেতাদের যোগাযোগের নম্বর হিসেবে দিতে চান। রাজি থাকলে তাঁকে এই কোড দিন: %s',
                $context['kitchen'] ?? 'একজন রাঁধুনি',
                $code,
            ),
            self::OrderBooked => sprintf(
                'দাওয়াত: আজ %s — %s, %s প্লেট, ৳%s। বক্স %s। খাবার হাতে পেলে এলাকা ম্যানেজারকে এই কোড বলবেন: %s',
                $context['slot'] ?? '',
                $context['title'] ?? '',
                $context['plates'] ?? '১',
                $context['total'] ?? '',
                $context['box'] ?? '',
                $code,
            ),
            self::PriceAsk => sprintf(
                'দাওয়াত: আজ %s — %s, প্লেট ৳%s (আপনার সীমা ৳%s)। নিতে চাইলে অ্যাপে "নেব" চাপুন বা এলাকা ম্যানেজারকে বলুন, %s মিনিটের মধ্যে। না জানালে আজ আসবে না।',
                $context['slot'] ?? '',
                $context['title'] ?? '',
                $context['price'] ?? '',
                $context['limit'] ?? '',
                $context['minutes'] ?? '৪৫',
            ),
            self::OneOffSelf => sprintf(
                'দাওয়াত: %s-এর %s, %s প্লেট, ৳%s বুক হয়েছে। বক্স %s। গৃহিণী ফোন করে জানাবেন কোথায় নেবেন।',
                $context['kitchen'] ?? '',
                $context['title'] ?? '',
                $context['plates'] ?? '১',
                $context['total'] ?? '',
                $context['box'] ?? '',
            ),
            self::CookNewOrder => sprintf(
                'দাওয়াত: নতুন অর্ডার — %s, %s প্লেট, বক্স %s%s। %s%s দিতে না পারলে '.($context['decline_minutes'] ?? Order::banglaDigits(Cutoffs::number('decline_minutes'))).' মিনিটের মধ্যে অ্যাপে জানান।',
                $context['title'] ?? '',
                $context['plates'] ?? '১',
                $context['box'] ?? '',
                filled($context['buyer'] ?? null) ? ', ক্রেতা '.$context['buyer'] : '',
                $context['receive'] ?? '',
                filled($context['note'] ?? null) ? ' ক্রেতা লিখেছেন: "'.$context['note'].'"।' : '',
            ),
            self::CookLateBooking => sprintf(
                'দাওয়াত: নতুন নিয়মিত গ্রাহক — আজ %s আপনার পোস্ট থেকে %s প্লেট আলাদা রাখুন (বক্স %s)। এলাকা ম্যানেজার %s নিতে আসবেন।',
                $context['slot'] ?? '',
                $context['plates'] ?? '১',
                $context['box'] ?? '',
                $context['manager'] ?? '',
            ),
            self::OrderDeclined => sprintf(
                'দাওয়াত: দুঃখিত, %s আজ বক্স %s দিতে পারছেন না। অর্ডারটা বাতিল হয়েছে।',
                $context['kitchen'] ?? 'গৃহিণী',
                $context['box'] ?? '',
            ),
            self::RoundComing => sprintf(
                'দাওয়াত: এলাকা ম্যানেজার %s %sটা বক্স নিতে আসছেন। বক্স তৈরি রাখুন। দেরি হলে অ্যাপে "আরও ১০ মিনিট লাগবে" চাপুন।',
                $context['when'] ?? 'একটু পরে',
                $context['boxes'] ?? '',
            ),
            self::CustomerWelcome => sprintf(
                'দাওয়াত: স্বাগতম%s! আপনার এলাকার গৃহিণীর ঘরের রান্না আসবে। খাবারের খবর আর ডেলিভারি কোড SMS-এ পাবেন। অ্যাপ: dawat.cloud — এই নম্বর দিয়ে ঢুকুন।',
                filled($context['name'] ?? null) ? ', '.$context['name'] : '',
            ),
            self::RoundReturn => sprintf(
                'দাওয়াত: এলাকা ম্যানেজার %s আসছেন — %s',
                $context['when'] ?? 'একটু পরে',
                $context['line'] ?? 'খালি বক্স ফেরত দিতে।',
            ),
            self::OfficeDrop => sprintf(
                'দাওয়াত: আজ %s %s-এর খাবার আসছে। এলাকা ম্যানেজার পৌঁছালে সব বক্স বুঝে নিয়ে তাঁকে এই কোড বলবেন: %s',
                $context['slot'] ?? '',
                $context['company'] ?? 'অফিস',
                $code,
            ),
            self::CookOff => sprintf(
                'দাওয়াত: আজ %s %s-এর রান্না নেই। আপনার এলাকা ম্যানেজার যোগাযোগ করবেন।',
                $context['slot'] ?? '',
                $context['kitchen'] ?? 'আপনার গৃহিণীর',
            ),
        };
    }
}
