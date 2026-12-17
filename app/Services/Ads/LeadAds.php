<?php

namespace App\Services\Ads;

use App\Models\AppSetting;
use App\Models\FormLead;
use App\Models\User;
use App\Services\Cx\CxIssues;
use App\Services\Messenger\Graph;
use App\Services\Push\Push;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * F195 (owner, 15 Dec): brings Meta lead-form leads into Dawat. The page token
 * (the same one the Messenger bot uses) reads the page's forms and their leads;
 * it needs the "leads_retrieval" permission. Meta's "leadgen" webhook brings a
 * lead at once; `ads:pull-leads` every 5 minutes catches anything missed.
 */
class LeadAds
{
    public const FIELDS = 'id,created_time,ad_id,ad_name,campaign_name,form_id,field_data,is_organic';

    /** @return array{ok:bool, new:int, error:?string} */
    public function pull(): array
    {
        $graph = config('services.messenger.graph');
        $token = Graph::pageToken();
        if ($token === '') {
            return $this->remember(false, 0, 'পেজের টোকেন নেই (অ্যাডমিন → Messenger-এ টোকেন দিন)');
        }
        try {
            $forms = Http::timeout(15)->get($graph.'/'.Graph::PAGE_ID.'/leadgen_forms', ['fields' => 'id,name', 'limit' => 100, 'access_token' => $token]);
            if ($forms->failed()) {
                return $this->remember(false, 0, $this->why($forms->json('error.message'), $forms->status()));
            }
            $since = (int) (AppSetting::get('lead_ads')['since'] ?? now()->subDays(30)->timestamp);
            $new = 0;
            foreach ((array) $forms->json('data', []) as $form) {
                $url = $graph.'/'.$form['id'].'/leads';
                $query = ['fields' => self::FIELDS, 'limit' => 100, 'access_token' => $token,
                    'filtering' => json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since - 3600]])];
                for ($page = 0; $page < 20 && $url; $page++) {
                    $r = Http::timeout(15)->get($url, $query);
                    if ($r->failed()) {
                        return $this->remember(false, $new, $this->why($r->json('error.message'), $r->status()));
                    }
                    foreach ((array) $r->json('data', []) as $lead) {
                        $new += $this->store($lead, $form['name'] ?? null) ? 1 : 0;
                    }
                    $url = $r->json('paging.next');
                    $query = [];
                }
            }
        } catch (ConnectionException) {
            return $this->remember(false, 0, 'Meta-র সার্ভারে পৌঁছানো যায়নি');
        }

        return $this->remember(true, $new, null, now()->timestamp);
    }

    /** From the leadgen webhook: fetch one lead by its id. */
    public function fetch(string $leadId): bool
    {
        try {
            $r = Http::timeout(15)->get(config('services.messenger.graph').'/'.$leadId, ['fields' => self::FIELDS, 'access_token' => Graph::pageToken()]);
        } catch (ConnectionException) {
            return false;
        }
        if ($r->failed()) {
            $this->remember(false, 0, $this->why($r->json('error.message'), $r->status()));

            return false;
        }

        return $this->store((array) $r->json());
    }

    /** F197: Meta sends multiple-choice answers as "গুলশান_১_/_২" — show them with spaces. */
    public static function tidy(?string $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace('_', ' ', (string) $v)));
    }

    /** Saves a lead once (by Meta's id). True when it is new. */
    public function store(array $lead, ?string $formName = null): bool
    {
        $id = (string) ($lead['id'] ?? '');
        if ($id === '' || FormLead::where('meta_lead_id', $id)->exists()) {
            return false;
        }
        $answers = collect($lead['field_data'] ?? [])
            ->mapWithKeys(fn ($f) => [(string) ($f['name'] ?? '') => self::tidy(implode(', ', (array) ($f['values'] ?? [])))])
            ->filter(fn ($v, $k) => $k !== '')->all();

        $pick = function (array $words) use ($answers): ?string {
            foreach ($answers as $q => $v) {
                $q = mb_strtolower($q);
                foreach ($words as $w) {
                    if (str_contains($q, $w)) {
                        return mb_substr($v, 0, 160) ?: null;
                    }
                }
            }

            return null;
        };

        $phone = PhoneNumber::normalize($pick(['phone', 'mobile', 'ফোন', 'মোবাইল']));
        $area = $pick(['এলাকা', 'area', 'location']);
        $test = str_contains(mb_strtolower(json_encode($answers, JSON_UNESCAPED_UNICODE)), 'dummy data')
            || str_contains(mb_strtolower(json_encode($answers, JSON_UNESCAPED_UNICODE)), '<test lead');

        $row = FormLead::create([
            'meta_lead_id' => $id,
            'form_id' => $lead['form_id'] ?? null,
            'form_name' => $formName ? mb_substr($formName, 0, 160) : null,
            'ad_id' => $lead['ad_id'] ?? null,
            'ad_name' => isset($lead['ad_name']) ? mb_substr($lead['ad_name'], 0, 160) : null,
            'campaign_name' => isset($lead['campaign_name']) ? mb_substr($lead['campaign_name'], 0, 160) : null,
            'lead_at' => isset($lead['created_time']) ? Carbon::parse($lead['created_time']) : now(),
            'name' => $pick(['full_name', 'name', 'নাম']),
            'phone' => $phone,
            'area' => $area ? mb_substr($area, 0, 60) : null,
            'outside' => ! FormLead::isInside($area),
            'office' => $pick(['অফিসের নাম', 'office name', 'company', 'অফিসের', 'ভবন']),
            'people' => mb_substr((string) $pick(['কতজন', 'people', 'how many']), 0, 40) ?: null,
            'start_when' => mb_substr((string) $pick(['কবে', 'start', 'when']), 0, 60) ?: null,
            'answers' => $answers,
            'is_test' => $test,
            'status' => 'new', // owner, 15 Dec: someone from outside the areas is called too
            'user_id' => $phone ? User::where('phone', $phone)->value('id') : null,
        ]);

        if (! $row->is_test) {
            $who = $row->name ?: 'নতুন লিড';
            CxIssues::staff()->each(fn ($uid) => Push::toUser($uid, (str_starts_with($id, 'web-') ? 'নতুন লিড ('.($row->campaign_name ?: 'ওয়েবসাইট').') — ' : 'অ্যাডের নতুন লিড — ').$who,
                trim(($row->area ?: '').($row->outside ? ' (এলাকার বাইরে)' : '').' '.($row->office ? '· '.$row->office : '')).' — এখনই ফোন করুন', '/admin/ad-leads', 'lead-'.$row->id));
        }

        return true;
    }

    private function why(?string $message, int $status): string
    {
        $m = (string) $message;
        if (str_contains($m, 'leads_retrieval') || str_contains($m, 'permission')) {
            return 'টোকেনে "leads_retrieval" অনুমতি নেই — ওপরের "ফেসবুক দিয়ে আবার যুক্ত করুন" চাপুন';
        }
        if (str_contains($m, 'expired') || str_contains($m, 'Session has') || str_contains($m, 'validating access token')) {
            return 'পেজের টোকেনের মেয়াদ শেষ — ওপরের "ফেসবুক দিয়ে আবার যুক্ত করুন" চাপুন (একবার করলে আর মেয়াদ শেষ হবে না)';
        }

        return mb_substr('Meta: '.($m ?: 'error '.$status), 0, 250);
    }

    /** @return array{ok:bool, new:int, error:?string} */
    private function remember(bool $ok, int $new, ?string $error, ?int $since = null): array
    {
        $prev = AppSetting::get('lead_ads');
        AppSetting::put('lead_ads', array_filter([
            ...$prev,
            'last_at' => now()->toIso8601String(),
            'error' => $error,
            'since' => $since ?? ($prev['since'] ?? null),
        ], fn ($v) => $v !== null));

        return ['ok' => $ok, 'new' => $new, 'error' => $error];
    }
}
