<?php

namespace App\Services\Contacts;

use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Resources\ShahidarApplications\ShahidarApplicationResource;
use App\Models\AdLead;
use App\Models\CallRequest;
use App\Models\ShahidarApplication;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\Roles;
use Illuminate\Support\Facades\Cache;

/**
 * F147 (owner, 4 Dec): everyone connected to Dawat as a phone contact, so a call
 * on the phone or WhatsApp shows who it is: "দাওয়াত গৃহিণী · রহিমা · উত্তর বাড্ডা".
 * Served read-only to the team's phones over CardDAV (DAVx5), see DavController.
 *
 * No locations — names, roles, areas and a link to the admin page only.
 */
class DawatContacts
{
    private const CACHE_KEY = 'dawat-contacts:v1';

    /**
     * One entry per phone number. Accounts win over applications, call-list rows and ad leads.
     *
     * @return array<string, array{uid: string, phone: string, name: string, note: string, rev: int}> keyed by uid
     */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, fn () => $this->build());
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Changes whenever any contact changes; DAVx5 asks for this to know when to sync. */
    public function version(): string
    {
        return substr(sha1(json_encode(array_map(fn ($c) => [$c['name'], $c['note'], $c['phone']], $this->all()))), 0, 16);
    }

    public function vcard(array $c): string
    {
        $esc = fn (string $s) => str_replace(['\\', "\n", ',', ';'], ['\\\\', '\\n', '\\,', '\;'], $s);

        return implode("\r\n", [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'UID:'.$c['uid'],
            'FN:'.$esc($c['name']),
            'N:'.$esc($c['name']).';;;;',
            'ORG:দাওয়াত',
            'TEL;TYPE=CELL:+88'.$c['phone'],
            'NOTE:'.$esc($c['note']),
            'CATEGORIES:দাওয়াত',
            'REV:'.gmdate('Ymd\THis\Z', $c['rev']),
            'END:VCARD',
        ])."\r\n";
    }

    private function build(): array
    {
        $out = [];
        $seen = [];
        $add = function (string $uid, ?string $phone, string $label, ?string $name, array $areas, array $notes, $updated) use (&$out, &$seen) {
            $phone = PhoneNumber::normalize((string) $phone);
            if (! $phone || isset($seen[$phone])) {
                return;
            }
            $seen[$phone] = true;
            $parts = array_values(array_filter(['দাওয়াত '.$label, trim((string) $name) ?: null, implode(', ', array_filter($areas)) ?: null]));
            $out[$uid] = [
                'uid' => $uid,
                'phone' => $phone,
                'name' => implode(' · ', $parts),
                'note' => implode("\n", array_filter($notes)),
                'rev' => $updated ? $updated->getTimestamp() : 0,
            ];
        };

        User::query()
            ->with(['roles:id,name', 'kitchen:id,user_id,area_id,display_name,status,updated_at', 'kitchen.area:id,name',
                'customer:id,user_id,area_id,status,updated_at', 'customer.area:id,name', 'shahidarAreas:id,name'])
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($add) {
                foreach ($users as $u) {
                    [$label, $areas, $notes] = $this->describe($u);
                    $add('user-'.$u->id, $u->phone, $label, $u->name, $areas, $notes, max($u->updated_at, $u->kitchen?->updated_at, $u->customer?->updated_at));
                }
            });

        ShahidarApplication::query()->with('areas:id,name')->orderBy('id')->each(function ($a) use ($add) {
            $add('am-application-'.$a->id, $a->phone, 'এলাকা ম্যানেজার আবেদন', $a->name, $a->areas->pluck('name')->all(),
                ['আবেদনের অবস্থা: '.($a->status?->label() ?? $a->status), ShahidarApplicationResource::getUrl('view', ['record' => $a->id])], $a->updated_at);
        });

        CallRequest::query()->whereNull('user_id')->orderBy('id')->each(function ($c) use ($add) {
            $add('call-'.$c->id, $c->phone, 'যোগাযোগ', $c->name, [], ['কল-লিস্টে আছে'], $c->updated_at);
        });

        AdLead::query()->whereNotNull('phone')->orderBy('id')->each(function ($l) use ($add) {
            $add('lead-'.$l->id, $l->phone, 'অ্যাড থেকে', $l->name, [], ['অ্যাডের চ্যাট থেকে নম্বর দিয়েছেন'], $l->updated_at);
        });

        return $out;
    }

    /** @return array{0: string, 1: list<string>, 2: list<string>} label, areas, notes */
    private function describe(User $u): array
    {
        $roles = $u->roles->pluck('name');
        $notes = [];
        $areas = [];

        if ($u->kitchen) {
            $areas[] = $u->kitchen->area?->name;
            $notes[] = 'রান্নাঘর: '.$u->kitchen->display_name.' · '.$u->kitchen->status->label();
            $notes[] = KitchenResource::getUrl('view', ['record' => $u->kitchen->id]);
        }
        if ($u->customer) {
            $areas[] = $u->customer->area?->name;
            $notes[] = 'গ্রাহক: '.$u->customer->status->label();
            $notes[] = CustomerResource::getUrl('view', ['record' => $u->customer->id]);
        }
        if ($u->all_areas) {
            $areas[] = 'সব এলাকা';
        } elseif ($u->shahidarAreas->isNotEmpty()) {
            $areas = array_merge($areas, $u->shahidarAreas->pluck('name')->all());
        }

        $staff = $roles->first(fn ($r) => ! in_array($r, Roles::all(), true));
        $label = match (true) {
            $roles->contains(Roles::ADMIN) => 'অ্যাডমিন',
            $staff !== null => $staff,
            $roles->contains(Roles::SHAHIDAR) => 'এলাকা ম্যানেজার',
            $u->kitchen !== null || $roles->contains(Roles::COOK) => 'গৃহিণী',
            default => 'গ্রাহক',
        };

        return [$label, array_values(array_unique(array_filter($areas))), $notes];
    }
}
