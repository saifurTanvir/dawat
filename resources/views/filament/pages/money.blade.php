@php($tk = fn (int $paisa) => \App\Support\BnDate::taka($paisa))
<x-filament-panels::page>
    {{-- Inside the page root: a Livewire component must have a single root element. --}}
    <style>.dawat-money th, .dawat-money td { padding: 8px 12px 8px 0; text-align: left; vertical-align: middle; } .dawat-money .r { text-align: right; } .dawat-money tbody tr { border-top: 1px solid rgb(229 231 235); } .dawat-money .muted { color: rgb(107 114 128); }
        /* Owner, 8 Dec: on a phone each row is a small card — label left, figure right, the button full width at the bottom */
        @media (max-width: 767px) {
            .dawat-money thead { display: none; }
            .dawat-money, .dawat-money tbody, .dawat-money tr, .dawat-money td { display: block; width: 100%; }
            .dawat-money tbody tr { padding: 12px 0; }
            .dawat-money td { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 3px 0 !important; text-align: right !important; }
            .dawat-money td::before { content: attr(data-label); color: rgb(107 114 128); text-align: left; font-weight: 400; flex-shrink: 0; }
            .dawat-money td[data-first] { display: block; text-align: left !important; font-weight: 600; font-size: 0.95rem; padding-bottom: 6px !important; }
            .dawat-money td[data-first] .muted { display: block; font-weight: 400; }
            .dawat-money td[data-first]::before, .dawat-money td[data-label=""]::before { content: none; }
            .dawat-money td[data-label=""] { display: block; padding-top: 10px !important; }
            .dawat-money td[data-label=""] > * , .dawat-money td[data-label=""] button { width: 100%; justify-content: center; }
        }
    </style>
    {{-- F186 (owner, 11 Dec): cash goes rider → Operation Head → Dawat; it is with whoever has confirmed getting it. --}}
    <x-filament::section heading="রাইডার আর অপারেশন হেডের কাছে নগদ" description="গ্রাহকের কাছ থেকে তোলা নগদ — রাইডার অপারেশন হেডকে দেন, উনি “বুঝে পেয়েছি” চাপলে টাকা ওনার কাছে ধরা হয়; তারপর উনি দাওয়াতকে দেন। এখনো দাওয়াতকে জমা দেওয়া হয়নি।">
        @if ($shahidars->isEmpty())
            <p class="text-sm text-gray-500">কারো কাছে জমা টাকা নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">কার কাছে</th><th>বক্স</th><th class="r">টাকা</th><th class="r">গৃহিণীদের দিয়েছেন</th><th class="r">জমা দেবেন</th><th></th></tr></thead>
                <tbody>
                    @foreach ($shahidars as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="কার কাছে" data-first class="py-2 font-medium">{{ $row['shahidar']->name }} <span class="muted">{{ $row['is_head'] ? 'অপারেশন হেড' : 'রাইডার' }} · {{ $row['shahidar']->phone }}</span>
                                @if ($row['said_given_paisa'])<span class="muted" style="color:#b45309">বলেছেন দাওয়াতকে {{ $tk($row['said_given_paisa']) }} দিয়েছেন — গুনে বুঝে নিন</span>@endif
                                @if ($row['sent_to_head_paisa'])<span class="muted">অপারেশন হেডকে {{ $tk($row['sent_to_head_paisa']) }} দিয়েছেন বলেছেন — উনি এখনো বুঝে নেননি</span>@endif
                            </td>
                            <td data-label="বক্স">{{ \App\Models\Order::banglaDigits($row['orders']) }}</td>
                            <td data-label="টাকা" class="r">{{ $tk($row['collected']) }}</td>
                            <td data-label="গৃহিণীদের দিয়েছেন" class="r">{{ $row['paid_cooks'] ? $tk($row['paid_cooks']) : '—' }}</td>
                            <td data-label="জমা দেবেন" class="r" style="font-weight:600">{{ $row['cash'] < 0 ? 'দাওয়াত দেবে '.$tk(-$row['cash']) : $tk($row['cash']) }}</td>
                            <td data-label="" class="r">{{ ($this->receiveCashAction)(['shahidar' => $row['shahidar']->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="এলাকা ম্যানেজারের আয় — দেওয়া বাকি" :description="'প্রতিটা পৌঁছে দেওয়া বক্সে: '.$amPayRule.' (সেটিংস → গ্রাহকের ডেলিভারি চার্জ পাতায় বদলানো যায়)।'">
        @if ($amPay->isEmpty())
            <p class="text-sm text-gray-500">কারো আয় দেওয়া বাকি নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">এলাকা ম্যানেজার</th><th>বক্স</th><th class="r">আয় বাকি</th><th></th></tr></thead>
                <tbody>
                    @foreach ($amPay as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="এলাকা ম্যানেজার" data-first class="py-2 font-medium">{{ $row['shahidar']->name }} <span class="muted">{{ $row['shahidar']->phone }}</span></td>
                            <td data-label="বক্স">{{ \App\Models\Order::banglaDigits($row['boxes']) }}</td>
                            <td data-label="আয় বাকি" class="r" style="font-weight:600">{{ $tk($row['owed']) }}</td>
                            <td data-label="" class="r">{{ ($this->payShahidarAction)(['shahidar' => $row['shahidar']->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @if ($payouts->isNotEmpty())
        <x-filament::section heading="গৃহিণীকে হাতে দেওয়া টাকা — নিশ্চিত হয়নি" description="এলাকা ম্যানেজার বাসায় গিয়ে টাকা দিয়েছেন বলেছেন; গৃহিণী অ্যাপে এখনো “পেয়েছি” চাপেননি, বা “পাইনি” বলেছেন। ফোন করে মিলিয়ে নিন।">
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">রান্নাঘর</th><th>এলাকা ম্যানেজার</th><th>কখন</th><th>বক্স</th><th class="r">টাকা</th><th>গৃহিণী</th></tr></thead>
                <tbody>
                    @foreach ($payouts as $s)
                        <tr>
                            <td data-label="রান্নাঘর" data-first class="py-2 font-medium">{{ $s->kitchen->display_name }} <span class="muted">{{ $s->kitchen->user->phone }}</span></td>
                            <td data-label="এলাকা ম্যানেজার">{{ $s->settler?->name }}</td>
                            <td data-label="কখন">{{ $s->created_at->timezone('Asia/Dhaka')->format('j M, g:i A') }}</td>
                            <td data-label="বক্স">{{ $s->orders_count }}</td>
                            <td data-label="টাকা" class="r">{{ $tk($s->amount_paisa) }}</td>
                            <td data-label="গৃহিণী" style="font-weight:600;color:{{ $s->cook_disputed_at ? 'rgb(185 28 28)' : 'rgb(107 114 128)' }}">{{ $s->cook_disputed_at ? 'পাইনি বলেছেন' : 'নিশ্চিত বাকি' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if ($returns->isNotEmpty())
        <x-filament::section heading="ফেরত রাউন্ড — গৃহিণী নিশ্চিত করেননি" description="এলাকা ম্যানেজার বক্স (আর টাকা) দিয়েছেন বলেছেন; গৃহিণী অ্যাপে এখনো “পেয়েছি” চাপেননি, বা “পাইনি” বলেছেন। ফোন করে মিলিয়ে নিন।">
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">রান্নাঘর</th><th>এলাকা ম্যানেজার</th><th>কখন</th><th>বক্স</th><th class="r">টাকা</th><th>গৃহিণী</th></tr></thead>
                <tbody>
                    @foreach ($returns as $s)
                        <tr>
                            <td data-label="রান্নাঘর" data-first class="py-2 font-medium">{{ $s->kitchen->display_name }} <span class="muted">{{ $s->kitchen->user->phone }}</span></td>
                            <td data-label="এলাকা ম্যানেজার">{{ $s->shahidar->name }}</td>
                            <td data-label="কখন">{{ \App\Support\BnDate::dayTime($s->picked_at) }}</td>
                            <td data-label="বক্স">{{ \App\Models\Order::banglaDigits($s->boxes) }}</td>
                            <td data-label="টাকা" class="r">{{ $s->paid_paisa ? $tk($s->paid_paisa) : '—' }}</td>
                            <td data-label="গৃহিণী" style="font-weight:600;color:{{ $s->cook_disputed_at ? 'rgb(185 28 28)' : 'rgb(107 114 128)' }}">{{ $s->cook_disputed_at ? 'পাইনি বলেছেন' : 'নিশ্চিত বাকি' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    {{-- F219 (owner, 18 Dec): pay a cook on her money day; the rest wait (they can still be paid early from the fold). --}}
    @php($cooksToday = $cooks->filter(fn ($r) => $r['kitchen']->paidOn(now('Asia/Dhaka'))))
    @php($cooksLater = $cooks->reject(fn ($r) => $r['kitchen']->paidOn(now('Asia/Dhaka'))))
    <x-filament::section heading="গৃহিণীদের পাওনা — আজ দিতে হবে" :description="'আজ যাঁদের টাকার দিন। পৌঁছানো বা রান্না-হয়ে-ফেরত আসা বক্সের খাবারের দাম, দাওয়াতের ফি আর ডেলিভারি খরচ বাদে। এখনকার সাধারণ নিয়ম: '.$feesLine">
        @if ($cooksToday->isEmpty())
            <p class="text-sm text-gray-500">আজ কারো টাকার দিন নয়।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">রান্নাঘর</th><th>সময়</th><th>বক্স</th><th class="r">খাবার</th><th class="r">দাওয়াতের ফি</th><th class="r">ডেলিভারি</th><th class="r">দিতে হবে</th><th></th></tr></thead>
                <tbody>
                    @foreach ($cooks->filter(fn ($r) => $r['kitchen']->paidOn(now('Asia/Dhaka'))) as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="রান্নাঘর" data-first class="py-2 font-medium">{{ $row['kitchen']->display_name }} <span class="muted">{{ $row['kitchen']->user->phone }} · টাকা নেন {{ $row['kitchen']->payLabel() }}</span></td>
                            <td data-label="সময়">{{ \App\Support\BnDate::day($row['from']) }} – {{ \App\Support\BnDate::day($row['to']) }}</td>
                            <td data-label="বক্স">{{ \App\Models\Order::banglaDigits($row['orders']) }}</td>
                            <td data-label="খাবার" class="r">{{ $tk($row['gross']) }}</td>
                            <td data-label="দাওয়াতের ফি" class="r">{{ $tk($row['commission']) }}</td>
                            <td data-label="ডেলিভারি" class="r">{{ $tk($row['delivery']) }}</td>
                            <td data-label="দিতে হবে" class="r" style="font-weight:600">{{ $tk($row['payable']) }}</td>
                            <td data-label="" class="r">{{ ($this->payCookAction)(['kitchen' => $row['kitchen']->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @if ($cooksLater->isNotEmpty())
        <x-filament::section heading="গৃহিণীদের পাওনা — পরে দিতে হবে" description="এঁদের টাকার দিন আজ নয়। আগে দিতে হলে কারণ নোটে লিখুন।" collapsible collapsed>
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">রান্নাঘর</th><th>সময়</th><th>বক্স</th><th class="r">খাবার</th><th class="r">দাওয়াতের ফি</th><th class="r">ডেলিভারি</th><th class="r">দিতে হবে</th><th></th></tr></thead>
                <tbody>
                    @foreach ($cooks->reject(fn ($r) => $r['kitchen']->paidOn(now('Asia/Dhaka'))) as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="রান্নাঘর" data-first class="py-2 font-medium">{{ $row['kitchen']->display_name }} <span class="muted">{{ $row['kitchen']->user->phone }} · টাকা নেন {{ $row['kitchen']->payLabel() }} · পরের দিন {{ \App\Support\BnDate::day($row['kitchen']->nextPayDay()) }}</span></td>
                            <td data-label="সময়">{{ \App\Support\BnDate::day($row['from']) }} – {{ \App\Support\BnDate::day($row['to']) }}</td>
                            <td data-label="বক্স">{{ \App\Models\Order::banglaDigits($row['orders']) }}</td>
                            <td data-label="খাবার" class="r">{{ $tk($row['gross']) }}</td>
                            <td data-label="দাওয়াতের ফি" class="r">{{ $tk($row['commission']) }}</td>
                            <td data-label="ডেলিভারি" class="r">{{ $tk($row['delivery']) }}</td>
                            <td data-label="দিতে হবে" class="r" style="font-weight:600">{{ $tk($row['payable']) }}</td>
                            <td data-label="" class="r">{{ ($this->payCookAction)(['kitchen' => $row['kitchen']->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <x-filament::section heading="বিলের গ্রাহকদের বাকি" description="সাপ্তাহিক/মাসিক বিলের গ্রাহক: খোলা বিলের বাকি আর এখনো বিল হয়নি এমন বক্স।">
        @if ($dues->isEmpty())
            <p class="text-sm text-gray-500">বিলের কোনো বাকি নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">গ্রাহক</th><th>খোলা বিল</th><th class="r">বিলের বাকি</th><th class="r">বিল হয়নি</th><th class="r">মোট বাকি</th></tr></thead>
                <tbody>
                    @foreach ($dues as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="গ্রাহক" data-first class="py-2 font-medium"><a href="{{ \App\Filament\Resources\Customers\CustomerResource::getUrl('view', ['record' => $row['customer']]) }}" style="text-decoration:underline">{{ $row['customer']->user->name }}</a> <span class="muted">{{ $row['customer']->user->phone }}</span></td>
                            <td data-label="খোলা বিল">
                                @forelse ($row['bills'] as $b)
                                    <a href="{{ \App\Filament\Resources\Bills\BillResource::getUrl('view', ['record' => $b]) }}" style="text-decoration:underline">{{ $b->number }}</a>@if (! $loop->last), @endif
                                @empty
                                    <span class="muted">—</span>
                                @endforelse
                            </td>
                            <td data-label="বিলের বাকি" class="r">{{ $tk($row['billed_due']) }}</td>
                            <td data-label="বিল হয়নি" class="r">{{ $tk($row['unbilled']) }} <span class="muted">({{ $row['unbilled_boxes'] }} বক্স)</span></td>
                            <td data-label="মোট বাকি" class="r" style="font-weight:600">{{ $tk($row['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="গ্রাহকের বাকি" description="খাবার পেয়েছেন কিন্তু টাকা তোলা হয়নি, বা বাসায় না থাকায় ফেরত গেছে।" collapsible>
        @if ($owing->isEmpty())
            <p class="text-sm text-gray-500">কারো বাকি নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">বক্স</th><th>গ্রাহক</th><th>এলাকা ম্যানেজার</th><th>অবস্থা</th><th class="r">টাকা</th></tr></thead>
                <tbody>
                    @foreach ($owing as $o)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td data-label="বক্স" data-first class="py-2">{{ $o->code() }}</td>
                            <td data-label="গ্রাহক">{{ $o->recipient()->name }} <span class="muted">{{ $o->recipient()->phone }}</span></td>
                            <td data-label="এলাকা ম্যানেজার">{{ $o->shahidar?->name ?? '—' }}</td>
                            <td data-label="অবস্থা">{{ $o->status->label() }}</td>
                            <td data-label="টাকা" class="r">{{ $tk($o->totalPaisa()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="সাম্প্রতিক হিসাব" collapsible collapsed>
        @if ($recent->isEmpty())
            <p class="text-sm text-gray-500">এখনো কোনো হিসাব হয়নি।</p>
        @else
            <ul class="space-y-1 text-sm">
                @foreach ($recent as $s)
                    <li>
                        {{ \App\Support\BnDate::dayTime($s->created_at) }} ·
                        {{ $s->kind === 'cook' ? 'পরিশোধ: '.$s->kitchen?->display_name : 'জমা নেওয়া: '.$s->shahidar?->name }} ·
                        {{ \App\Models\Order::banglaDigits($s->orders_count) }} বক্স · <strong>{{ $tk($s->amount_paisa) }}</strong>
                        @if ($s->note) <span class="muted">({{ $s->note }})</span> @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
    <x-filament-actions::modals />
</x-filament-panels::page>
