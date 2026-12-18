@php($tk = fn (int $p) => ($p < 0 ? '− ' : '').\App\Support\BnDate::taka(abs($p)))
@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
@php($t = $r['totals'])
@php($p = $r['profit'])
<x-filament-panels::page>
    <style>.dawat-rec th, .dawat-rec td { padding: 6px 10px 6px 0; text-align: left; } .dawat-rec .r { text-align: right; } .dawat-rec tbody tr { border-top: 1px solid rgb(229 231 235); } .dawat-rec .muted { color: rgb(107 114 128); } .dawat-card { border: 1px solid rgb(229 231 235); border-radius: 12px; padding: 12px; } .dawat-card b { display:block; font-size: 1.15rem; }</style>
    {{-- F221 (owner, 18 Dec) --}}
    <div class="flex flex-wrap items-end gap-2">
        @foreach (['today' => 'আজ', 'yesterday' => 'গতকাল', 'week' => 'এই সপ্তাহ', 'last_week' => 'গত সপ্তাহ', 'month' => 'এই মাস', 'last_month' => 'গত মাস', 'custom' => 'তারিখ বেছে'] as $key => $label)
            <x-filament::button :color="$period === $key ? 'primary' : 'gray'" size="sm" wire:click="$set('period', '{{ $key }}')">{{ $label }}</x-filament::button>
        @endforeach
        @if ($period === 'custom')
            <input type="date" wire:model.live="from" class="rounded-lg border-gray-300 text-sm dark:bg-gray-800" />
            <input type="date" wire:model.live="to" class="rounded-lg border-gray-300 text-sm dark:bg-gray-800" />
        @endif
        <x-filament::button size="sm" color="success" icon="heroicon-o-arrow-down-tray" wire:click="download">এক্সেল নামান</x-filament::button>
    </div>
    <p class="text-sm text-gray-500">{{ \App\Support\BnDate::day($r['from']) }}@if ($r['from'] !== $r['to']) – {{ \App\Support\BnDate::day($r['to']) }}@endif · {{ $bn($t['boxes']) }}টা বক্স, {{ $bn($t['plates']) }} প্লেট</p>

    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div class="dawat-card"><span class="text-sm text-gray-500">গ্রাহকের মোট / দিয়েছেন</span><b>{{ $tk($t['customers_owe']) }}</b><span class="text-sm">দিয়েছেন {{ $tk($t['customers_paid']) }}</span></div>
        <div class="dawat-card"><span class="text-sm text-gray-500">গৃহিণীর পাওনা / দেওয়া</span><b>{{ $tk($t['cooks_earned']) }}</b><span class="text-sm">দেওয়া {{ $tk($t['cooks_paid']) }}</span></div>
        <div class="dawat-card"><span class="text-sm text-gray-500">রাইডারের নগদ / হাতে এখন</span><b>{{ $tk($t['riders_cash']) }}</b><span class="text-sm">হাতে {{ $tk($t['riders_held']) }}</span></div>
        <div class="dawat-card"><span class="text-sm text-gray-500">দাওয়াতের নিট লাভ</span><b style="color:{{ $t['profit'] >= 0 ? '#15803d' : '#b91c1c' }}">{{ $tk($t['profit']) }}</b><span class="text-sm">{{ $t['mismatches'] ? $bn($t['mismatches']).'টা অমিল' : 'সব মিলেছে' }}</span></div>
    </div>

    <x-filament::section :heading="$r['mismatches']->isEmpty() ? 'অমিল নেই' : 'অমিল ('.$bn($r['mismatches']->count()).'টা)'" :description="$r['mismatches']->isEmpty() ? 'এই সময়ের সব হিসাব মিলেছে।' : 'যেগুলো মিলছে না — একটা একটা করে ঠিক করুন।'">
        @foreach ($r['mismatches'] as $m)
            <p class="text-sm"><span style="color:#b91c1c;font-weight:600">{{ $m['what'] }}</span> · {{ $m['detail'] }}</p>
        @endforeach
    </x-filament::section>

    <x-filament::section heading="দাওয়াতের লাভ" description="এই সময়ের পৌঁছানো বক্স থেকে। গ্রাহক যা দেবেন − গৃহিণী যা পাবেন − রাইডার ও অপারেশন হেডের পারিশ্রমিক − বক্সের খরচ − হাতে লেখা খরচ।">
        <table class="dawat-rec w-full text-sm"><tbody>
            <tr><td>গ্রাহক দেবেন</td><td class="r">{{ $tk($p['customers']) }}</td></tr>
            <tr><td>গৃহিণী পাবেন</td><td class="r">− {{ $tk($p['cooks']) }}</td></tr>
            <tr><td class="muted">তার মধ্যে: দাওয়াতের ফি {{ $tk($p['dawat_fee']) }}, ডেলিভারির টাকা {{ $tk($p['delivery_in']) }}, অফারে ছাড় {{ $tk($p['offers']) }}, রিসিভারের ছাড় {{ $tk($p['receiver']) }}</td><td></td></tr>
            <tr><td>রাইডারের পারিশ্রমিক</td><td class="r">− {{ $tk($p['rider_pay']) }}</td></tr>
            <tr><td>অপারেশন হেডের পারিশ্রমিক</td><td class="r">− {{ $tk($p['ops_pay']) }}</td></tr>
            <tr><td>খাবারের বক্সের খরচ</td><td class="r">− {{ $tk($p['box_cost']) }}</td></tr>
            <tr style="font-weight:600"><td>কাজের লাভ</td><td class="r">{{ $tk($p['gross']) }}</td></tr>
            <tr><td>হাতে লেখা খরচ (ক্যাশবাক্স)</td><td class="r">− {{ $tk($p['expenses']) }}</td></tr>
            <tr style="font-weight:700"><td>নিট লাভ</td><td class="r">{{ $tk($p['net']) }}</td></tr>
        </tbody></table>
    </x-filament::section>

    <x-filament::section heading="গ্রাহক" collapsible>
        <table class="dawat-rec w-full text-sm">
            <thead><tr class="muted"><th>গ্রাহক</th><th>টাকা দেন</th><th class="r">বক্স</th><th class="r">মোট</th><th class="r">দিয়েছেন</th><th class="r">বিলে</th><th class="r">বাকি</th></tr></thead>
            <tbody>@foreach ($r['customers'] as $c)<tr><td>{{ $c['name'] }} <span class="muted">{{ $c['phone'] }}</span></td><td class="muted">{{ $c['billing'] }}</td><td class="r">{{ $bn($c['boxes']) }}</td><td class="r">{{ $tk($c['amount']) }}</td><td class="r">{{ $tk($c['paid']) }}</td><td class="r">{{ $tk($c['on_bill']) }}</td><td class="r" style="font-weight:600">{{ $tk($c['due']) }}</td></tr>@endforeach</tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="গৃহিণী" collapsible>
        <table class="dawat-rec w-full text-sm">
            <thead><tr class="muted"><th>গৃহিণী</th><th>টাকা নেন</th><th class="r">বক্স</th><th class="r">পাবেন</th><th class="r">পেয়েছেন</th><th class="r">বাকি</th></tr></thead>
            <tbody>@foreach ($r['cooks'] as $c)<tr><td>{{ $c['name'] }} <span class="muted">{{ $c['phone'] }}</span></td><td class="muted">{{ $c['pay'] }} · পরের {{ $c['next'] }}</td><td class="r">{{ $bn($c['boxes']) }}</td><td class="r">{{ $tk($c['earned']) }}</td><td class="r">{{ $tk($c['paid']) }}</td><td class="r" style="font-weight:600">{{ $tk($c['due']) }}</td></tr>@endforeach</tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="রাইডার" collapsible>
        <table class="dawat-rec w-full text-sm">
            <thead><tr class="muted"><th>রাইডার</th><th class="r">বক্স</th><th class="r">নগদ তুলেছেন</th><th class="r">জমা দিয়েছেন</th><th class="r">হাতে এখন</th><th class="r">পারিশ্রমিক হয়েছে / পেয়েছেন</th></tr></thead>
            <tbody>@foreach ($r['riders'] as $x)<tr><td>{{ $x['name'] }} <span class="muted">{{ $x['phone'] }}</span></td><td class="r">{{ $bn($x['boxes']) }}</td><td class="r">{{ $tk($x['collected']) }}</td><td class="r">{{ $tk($x['handed']) }}</td><td class="r" style="font-weight:600">{{ $tk($x['held']) }}</td><td class="r">{{ $tk($x['pay_earned']) }} / {{ $tk($x['pay_paid']) }}</td></tr>@endforeach</tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="দাওয়াতের ক্যাশবাক্স" description="বিস্তারিত: প্রধান → দাওয়াতের ক্যাশবাক্স">
        @foreach (['cash' => 'নগদ', 'bkash' => 'বিকাশ'] as $k => $label)
            @php($m = $r['cash']['methods'][$k])
            <p class="text-sm"><b>{{ $label }}:</b> শুরুতে {{ $tk($m['open']) }} · এলো {{ $tk($m['in']) }} · গেল {{ $tk($m['out']) }} · শেষে <b>{{ $tk($m['close']) }}</b></p>
        @endforeach
    </x-filament::section>

    <x-filament::section heading="বন্ধ করা হিসাব" description="রোজ রাত ১০টায় দিন, শনিবার রাতে সপ্তাহ (রবি–শনি), মাসের শেষ রাতে মাস। বন্ধের পরে কোনো বক্সের টাকা বদলালে এখানে লাল করে দেখায়।">
        @if ($closes->isEmpty())
            <p class="text-sm text-gray-500">এখনো কোনো হিসাব বন্ধ হয়নি — আজ রাত ১০টায় প্রথমটা হবে।</p>
        @else
            <table class="dawat-rec w-full text-sm">
                <thead><tr class="muted"><th>হিসাব</th><th>সময়</th><th class="r">লাভ</th><th class="r">অমিল</th><th></th></tr></thead>
                <tbody>
                    @foreach ($closes as $c)
                        <tr>
                            <td>{{ \App\Models\MoneyClose::KINDS[$c->kind] }}</td>
                            <td>{{ \App\Support\BnDate::day($c->period_from) }}@if (! $c->period_from->equalTo($c->period_to)) – {{ \App\Support\BnDate::day($c->period_to) }}@endif
                                @foreach ($changed[$c->id] ?? [] as $ch)<br><span style="color:#b91c1c">বন্ধের পরে বদল: {{ $ch['what'] }} {{ $tk($ch['before']) }} → {{ $tk($ch['now']) }}</span>@endforeach
                            </td>
                            <td class="r">{{ $tk((int) ($c->totals['profit'] ?? 0)) }}</td>
                            <td class="r">{{ $bn($c->totals['mismatches'] ?? 0) }}</td>
                            <td class="r">@if ($c->file)<x-filament::link tag="button" wire:click="downloadClose({{ $c->id }})">এক্সেল</x-filament::link>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
