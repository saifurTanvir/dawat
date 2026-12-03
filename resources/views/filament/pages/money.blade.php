@php($tk = fn (int $paisa) => \App\Support\BnDate::taka($paisa))
<x-filament-panels::page>
    {{-- Inside the page root: a Livewire component must have a single root element. --}}
    <style>.dawat-money th, .dawat-money td { padding: 8px 12px 8px 0; text-align: left; vertical-align: middle; } .dawat-money .r { text-align: right; } .dawat-money tbody tr { border-top: 1px solid rgb(229 231 235); } .dawat-money .muted { color: rgb(107 114 128); }</style>
    <x-filament::section heading="এলাকা ম্যানেজারের কাছে নগদ" description="ডেলিভারিতে তোলা টাকা, ফেরত রাউন্ডে গৃহিণীদের হাতে দেওয়া টাকা বাদে — এখনো দাওয়াতকে জমা দেওয়া হয়নি।">
        @if ($shahidars->isEmpty())
            <p class="text-sm text-gray-500">কারো কাছে জমা টাকা নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">এলাকা ম্যানেজার</th><th>বক্স</th><th class="r">তোলা</th><th class="r">গৃহিণীদের দিয়েছেন</th><th class="r">জমা দেবেন</th><th></th></tr></thead>
                <tbody>
                    @foreach ($shahidars as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2 font-medium">{{ $row['shahidar']->name }} <span class="muted">{{ $row['shahidar']->phone }}</span></td>
                            <td>{{ \App\Models\Order::banglaDigits($row['orders']) }}</td>
                            <td class="r">{{ $tk($row['collected']) }}</td>
                            <td class="r">{{ $row['paid_cooks'] ? $tk($row['paid_cooks']) : '—' }}</td>
                            <td class="r" style="font-weight:600">{{ $row['cash'] < 0 ? 'দাওয়াত দেবে '.$tk(-$row['cash']) : $tk($row['cash']) }}</td>
                            <td class="r">{{ ($this->receiveCashAction)(['shahidar' => $row['shahidar']->id]) }}</td>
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
                            <td class="py-2 font-medium">{{ $row['shahidar']->name }} <span class="muted">{{ $row['shahidar']->phone }}</span></td>
                            <td>{{ \App\Models\Order::banglaDigits($row['boxes']) }}</td>
                            <td class="r" style="font-weight:600">{{ $tk($row['owed']) }}</td>
                            <td class="r">{{ ($this->payShahidarAction)(['shahidar' => $row['shahidar']->id]) }}</td>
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
                            <td class="py-2 font-medium">{{ $s->kitchen->display_name }} <span class="muted">{{ $s->kitchen->user->phone }}</span></td>
                            <td>{{ $s->settler?->name }}</td>
                            <td>{{ $s->created_at->timezone('Asia/Dhaka')->format('j M, g:i A') }}</td>
                            <td>{{ $s->orders_count }}</td>
                            <td class="r">{{ $tk($s->amount_paisa) }}</td>
                            <td style="font-weight:600;color:{{ $s->cook_disputed_at ? 'rgb(185 28 28)' : 'rgb(107 114 128)' }}">{{ $s->cook_disputed_at ? 'পাইনি বলেছেন' : 'নিশ্চিত বাকি' }}</td>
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
                            <td class="py-2 font-medium">{{ $s->kitchen->display_name }} <span class="muted">{{ $s->kitchen->user->phone }}</span></td>
                            <td>{{ $s->shahidar->name }}</td>
                            <td>{{ \App\Support\BnDate::dayTime($s->picked_at) }}</td>
                            <td>{{ \App\Models\Order::banglaDigits($s->boxes) }}</td>
                            <td class="r">{{ $s->paid_paisa ? $tk($s->paid_paisa) : '—' }}</td>
                            <td style="font-weight:600;color:{{ $s->cook_disputed_at ? 'rgb(185 28 28)' : 'rgb(107 114 128)' }}">{{ $s->cook_disputed_at ? 'পাইনি বলেছেন' : 'নিশ্চিত বাকি' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <x-filament::section heading="গৃহিণীদের পাওনা" :description="'পৌঁছানো বা রান্না-হয়ে-ফেরত আসা বক্সের খাবারের দাম, দাওয়াতের ফি আর ডেলিভারি খরচ বাদে। এখনকার সাধারণ নিয়ম: '.$feesLine">
        @if ($cooks->isEmpty())
            <p class="text-sm text-gray-500">কারো পাওনা বাকি নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">রান্নাঘর</th><th>সময়</th><th>বক্স</th><th class="r">খাবার</th><th class="r">দাওয়াতের ফি</th><th class="r">ডেলিভারি</th><th class="r">দিতে হবে</th><th></th></tr></thead>
                <tbody>
                    @foreach ($cooks as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2 font-medium">{{ $row['kitchen']->display_name }} <span class="muted">{{ $row['kitchen']->user->phone }} · টাকা নেন {{ $row['kitchen']->payLabel() }}</span></td>
                            <td>{{ \App\Support\BnDate::day($row['from']) }} – {{ \App\Support\BnDate::day($row['to']) }}</td>
                            <td>{{ \App\Models\Order::banglaDigits($row['orders']) }}</td>
                            <td class="r">{{ $tk($row['gross']) }}</td>
                            <td class="r">{{ $tk($row['commission']) }}</td>
                            <td class="r">{{ $tk($row['delivery']) }}</td>
                            <td class="r" style="font-weight:600">{{ $tk($row['payable']) }}</td>
                            <td class="r">{{ ($this->payCookAction)(['kitchen' => $row['kitchen']->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="বিলের গ্রাহকদের বাকি" description="সাপ্তাহিক/মাসিক বিলের গ্রাহক: খোলা বিলের বাকি আর এখনো বিল হয়নি এমন বক্স।">
        @if ($dues->isEmpty())
            <p class="text-sm text-gray-500">বিলের কোনো বাকি নেই।</p>
        @else
            <table class="dawat-money w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">গ্রাহক</th><th>খোলা বিল</th><th class="r">বিলের বাকি</th><th class="r">বিল হয়নি</th><th class="r">মোট বাকি</th></tr></thead>
                <tbody>
                    @foreach ($dues as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2 font-medium"><a href="{{ \App\Filament\Resources\Customers\CustomerResource::getUrl('view', ['record' => $row['customer']]) }}" style="text-decoration:underline">{{ $row['customer']->user->name }}</a> <span class="muted">{{ $row['customer']->user->phone }}</span></td>
                            <td>
                                @forelse ($row['bills'] as $b)
                                    <a href="{{ \App\Filament\Resources\Bills\BillResource::getUrl('view', ['record' => $b]) }}" style="text-decoration:underline">{{ $b->number }}</a>@if (! $loop->last), @endif
                                @empty
                                    <span class="muted">—</span>
                                @endforelse
                            </td>
                            <td class="r">{{ $tk($row['billed_due']) }}</td>
                            <td class="r">{{ $tk($row['unbilled']) }} <span class="muted">({{ $row['unbilled_boxes'] }} বক্স)</span></td>
                            <td class="r" style="font-weight:600">{{ $tk($row['total']) }}</td>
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
                            <td class="py-2">{{ $o->code() }}</td>
                            <td>{{ $o->recipient()->name }} <span class="muted">{{ $o->recipient()->phone }}</span></td>
                            <td>{{ $o->shahidar?->name ?? '—' }}</td>
                            <td>{{ $o->status->label() }}</td>
                            <td class="r">{{ $tk($o->totalPaisa()) }}</td>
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
