<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\FormLead;
use App\Services\Ads\LeadAds;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * F204 (owner, 17 Dec): the same questions as the Facebook lead form, on our own site
 * (dawat.cloud/office). The WhatsApp away message links here; a filled form lands in
 * admin → "অ্যাডের লিড" exactly like a Meta lead, so Customer Experience calls them the same way.
 */
class WebLeadController extends Controller
{
    public const AREAS = ['বাড্ডা / শাহজাদপুর', 'গুলশান ১ / ২', 'বনানী / নিকেতন', 'বারিধারা / বসুন্ধরা', 'আফতাবনগর / বনশ্রী', 'অন্য এলাকা'];

    public const PEOPLE = ['শুধু আমি', '২–৫ জন', '৬–১০ জন', '১০ জনের বেশি'];

    public const WHEN = ['আজ', 'কাল', 'সামনের রবিবার', 'অন্য দিন'];

    public const SOURCES = ['wa' => 'WhatsApp', 'fb' => 'Facebook', 'msgr' => 'Messenger', 'sms' => 'SMS'];

    public function show(Request $request)
    {
        return view('lead.form', [
            'src' => $this->source($request),
            'meta' => [
                'title' => 'অফিসে দুপুরে ঘরের খাবার · দাওয়াত',
                'description' => 'পাড়ার গৃহিণী নিজের পরিবারের জন্য যা রাঁধেন, সেই রান্না থেকেই আপনার প্লেট। নাম আর ফোন দিন — আমরা কল করব।',
                'url' => url('/office'), 'canonical' => url('/office'), 'image' => null,
            ],
        ]);
    }

    public function store(Request $request)
    {
        if (filled($request->input('website'))) { // bots fill hidden fields
            return redirect()->route('lead.thanks');
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'area' => ['required', 'in:'.implode(',', self::AREAS)],
            'office' => ['nullable', 'string', 'max:160'],
            'people' => ['required', 'in:'.implode(',', self::PEOPLE)],
            'when' => ['required', 'in:'.implode(',', self::WHEN)],
            'src' => ['nullable', 'string', 'max:10'],
        ], [
            'name.required' => 'আপনার নাম লিখুন',
            'phone.required' => 'মোবাইল নম্বর লিখুন',
            'area.*' => 'এলাকা বেছে নিন',
            'people.*' => 'কতজন খাবেন বেছে নিন',
            'when.*' => 'কবে থেকে বেছে নিন',
        ]);
        $phone = PhoneNumber::normalize($data['phone']);
        if (! $phone) {
            return back()->withInput()->withErrors(['phone' => 'নম্বরটা ঠিক নেই — ০১ দিয়ে ১১ সংখ্যা লিখুন']);
        }
        // Same number twice in a day: one lead is enough.
        if (FormLead::where('phone', $phone)->where('lead_at', '>=', now()->subDay())->exists()) {
            return redirect()->route('lead.thanks');
        }
        $src = self::SOURCES[$data['src'] ?? ''] ?? 'ওয়েবসাইট';
        app(LeadAds::class)->store([
            'id' => 'web-'.Str::uuid(),
            'created_time' => now()->toIso8601String(),
            'campaign_name' => $src,
            'ad_name' => 'dawat.cloud/office',
            'field_data' => [
                ['name' => 'full_name', 'values' => [$data['name']]],
                ['name' => 'phone_number', 'values' => [$phone]],
                ['name' => 'আপনার অফিস কোন এলাকায়?', 'values' => [$data['area']]],
                ['name' => 'অফিসের নাম আর ভবন', 'values' => [(string) ($data['office'] ?? '')]],
                ['name' => 'অফিস থেকে কতজন খেতে চান?', 'values' => [$data['people']]],
                ['name' => 'কবে থেকে খাবার চান?', 'values' => [$data['when']]],
            ],
        ], 'ওয়েব ফর্ম ('.$src.')');

        return redirect()->route('lead.thanks');
    }

    public function thanks()
    {
        return view('lead.thanks', ['meta' => ['title' => 'ধন্যবাদ · দাওয়াত', 'description' => '', 'url' => url('/office'), 'canonical' => url('/office'), 'image' => null]]);
    }

    private function source(Request $request): string
    {
        $s = (string) $request->query('src', '');

        return array_key_exists($s, self::SOURCES) ? $s : '';
    }
}
