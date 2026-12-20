@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
@php($go = fn (string $list, ?int $zone = null, ?int $area = null) => \App\Filament\Pages\DashboardList::link($list, $zone, $day, null, $area))
<x-filament-widgets::widget>
    <x-filament::section id="dw-zones">
        <x-slot name="heading">জোনের হিসাব</x-slot>
        <x-slot name="description">জোনে চাপ দিলে এলাকা ধরে ভাগ দেখাবে। বক্স গোনা হয় গৃহিণীর এলাকা ধরে; বাড্ডার এলাকাগুলো শুধু বাড্ডা জোনে।</x-slot>
        <style>
            .dw-z { display: grid; gap: 8px; }
            .dw-z details { border: 1px solid rgba(128, 128, 128, .25); border-radius: 12px; }
            .dw-z summary { cursor: pointer; padding: 10px 12px; list-style: none; }
            .dw-z summary::-webkit-details-marker { display: none; }
            .dw-z .name { font-weight: 700; display: flex; justify-content: space-between; gap: 8px; }
            .dw-z .nums { display: grid; grid-template-columns: repeat(auto-fit, minmax(90px, 1fr)); gap: 4px 10px; margin-top: 6px; font-size: .85rem; }
            .dw-z .nums b { font-size: 1rem; }
            .dw-z .fill { height: 6px; border-radius: 99px; background: rgba(128, 128, 128, .15); overflow: hidden; margin-top: 8px; }
            .dw-z .fill i { display: block; height: 100%; background: #1e5b3f; }
            .dw-z .fill i.full { background: #dc2626; }
            .dw-z .areas { overflow-x: auto; padding: 0 12px 12px; }
            .dw-z table { width: 100%; font-size: .82rem; border-collapse: collapse; white-space: nowrap; }
            .dw-z th, .dw-z td { padding: 6px 8px 6px 0; text-align: left; }
            .dw-z th { opacity: .65; font-weight: 500; }
            .dw-z tbody tr { border-top: 1px solid rgba(128, 128, 128, .2); }
            .dw-z a.n { text-decoration: underline; text-underline-offset: 3px; color: inherit; }
        </style>
        <div class="dw-z">
            @forelse ($zones as $z)
                @php($r = $z['row'])
                @php($pct = $r['plates'] ? min(100, (int) round(100 * $r['booked'] / $r['plates'])) : 0)
                <details @if ($open) open @endif>
                    <summary>
                        <div class="name"><span>{{ $z['name'] }}</span><span style="font-weight: 500; font-size: .8rem; opacity: .7">প্লেট ভরা {{ $bn($pct) }}% ▾</span></div>
                        <div class="nums">
                            <a class="n" href="{{ $go('cooks', $z['key'] >= 0 ? $z['key'] : null) }}">গৃহিণী <b>{{ $bn($r['cooks']) }}</b></a>
                            <a class="n" href="{{ $go('customers', $z['key'] >= 0 ? $z['key'] : null) }}">গ্রাহক <b>{{ $bn($r['customers']) }}</b></a>
                            <a class="n" href="{{ $go('managers', $z['key'] >= 0 ? $z['key'] : null) }}">ম্যানেজার <b>{{ $bn($r['managers']) }}</b></a>
                            <a class="n" href="{{ $go('boxes_total', $z['key'] >= 0 ? $z['key'] : null) }}">{{ $isToday ? 'আজ' : 'গতকাল' }} বক্স <b>{{ $bn($r['today']) }}</b></a>
                            <a class="n" href="{{ $go('boxes_delivered', $z['key'] >= 0 ? $z['key'] : null) }}">পৌঁছেছে <b>{{ $bn($r['delivered']) }}</b></a>
                            <a class="n" href="{{ $go('boxes_left', $z['key'] >= 0 ? $z['key'] : null) }}">বাকি <b @if ($r['left']) style="color: #d97706" @endif>{{ $bn($r['left']) }}</b></a>
                            <a class="n" href="{{ $go('customers_tomorrow', $z['key'] >= 0 ? $z['key'] : null) }}">কাল <b>{{ $bn($r['tomorrow']) }}</b></a>
                        </div>
                        <div class="fill"><i class="{{ $pct >= 90 ? 'full' : '' }}" style="width: {{ $pct }}%"></i></div>
                    </summary>
                    <div class="areas">
                        <table>
                            <thead><tr><th>এলাকা</th><th>গৃহিণী</th><th>গ্রাহক</th><th>বক্স</th><th>পৌঁছেছে</th><th>বাকি</th><th>বাতিল</th><th>কাল</th><th>প্লেট (ধরা/মোট)</th></tr></thead>
                            <tbody>
                                @foreach ($z['areas'] as $a)
                                    <tr>
                                        <td>{{ $a['name'] }}</td>
                                        @foreach (['cooks' => 'cooks', 'customers' => 'customers', 'today' => 'boxes_total', 'delivered' => 'boxes_delivered', 'left' => 'boxes_left', 'cancelled' => 'boxes_cancelled', 'tomorrow' => 'customers_tomorrow'] as $f => $list)
                                            <td><a class="n" href="{{ $go($list, null, $a['id']) }}">{{ $bn($a[$f]) }}</a></td>
                                        @endforeach<td>{{ $bn($a['booked']) }}/{{ $bn($a['plates']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @empty
                <div style="opacity: .7">এখনো কোনো জোনে গৃহিণী বা গ্রাহক নেই।</div>
            @endforelse
            @if ($allAreas->isNotEmpty())
                <div style="font-size: .85rem; opacity: .85">সব জোনের ম্যানেজার ({{ $bn($allAreas->count()) }} জন, ওপরের জোনগুলোতে গোনা হয়নি): {{ $allAreas->implode(', ') }}</div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
