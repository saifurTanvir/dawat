@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
@php($go = fn (string $list, ?string $slot = null) => \App\Filament\Pages\DashboardList::link($list, $zone, $day, $slot))
@php($money_url = rescue(fn () => \App\Filament\Pages\Money::getUrl(), null, false))
@php($tk = fn ($p) => '৳'.\App\Models\Order::banglaDigits(number_format(intdiv((int) $p, 100))))
<div wire:poll.60s>
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">{{ $isToday ? 'আজ' : 'গতকাল' }} — {{ $zoneName }}</x-slot>
        <x-slot name="description">প্রতি মিনিটে নিজে থেকে নতুন হয়। নিয়মিত গ্রাহক আর ফিডের সব বক্স।</x-slot>
        <style>
            .dw-today { display: grid; gap: 14px; }
            .dw-meal { border: 1px solid rgba(128, 128, 128, .25); border-radius: 12px; padding: 12px; }
            .dw-meal h4 { font-weight: 700; margin: 0 0 8px; display: flex; justify-content: space-between; }
            .dw-steps { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; }
            .dw-step { display: block; text-decoration: none; color: inherit; text-align: center; padding: 8px 4px; border-radius: 8px; background: rgba(128, 128, 128, .08); }
            .dw-step b { display: block; font-size: 1.35rem; line-height: 1.2; }
            .dw-step span { font-size: .75rem; opacity: .75; }
            .dw-step.hot { background: rgba(217, 119, 6, .14); }
            .dw-step.done { background: rgba(30, 91, 63, .14); }
            a.dw-step:hover { outline: 2px solid rgba(30, 91, 63, .4); }
            .dw-today a.n { text-decoration: underline; text-underline-offset: 3px; color: inherit; }
            .dw-bar { height: 8px; border-radius: 99px; background: rgba(128, 128, 128, .15); overflow: hidden; margin-top: 10px; display: flex; }
            .dw-bar i { display: block; height: 100%; }
            .dw-note { font-size: .8rem; opacity: .75; margin-top: 6px; }
            .dw-grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; }
            .dw-box { border: 1px solid rgba(128, 128, 128, .25); border-radius: 12px; padding: 12px; }
            .dw-box h5 { font-size: .8rem; opacity: .7; margin: 0 0 6px; font-weight: 600; }
            .dw-box .big { display: block; font-size: 1.25rem; font-weight: 700; }
            .dw-box ul { margin: 6px 0 0; padding: 0; list-style: none; font-size: .85rem; }
            .dw-box li { padding: 2px 0; }
            .dw-box a { text-decoration: underline; }
        </style>
        <div class="dw-today">
            <div class="dw-grid2">
                @foreach ($funnel as $slotKey => $f)
                    @php($all = max(1, $f['total']))
                    <div class="dw-meal">
                        <h4><span>{{ $f['label'] }}</span><a class="n" href="{{ $go('boxes_total', $slotKey) }}">মোট {{ $bn($f['total']) }} বক্স</a></h4>
                        <div class="dw-steps">
                            <a class="dw-step {{ $f['waiting'] ? 'hot' : '' }}" href="{{ $go('boxes_waiting', $slotKey) }}"><b>{{ $bn($f['waiting']) }}</b><span>রান্না চলছে</span></a>
                            <a class="dw-step {{ $f['ready'] ? 'hot' : '' }}" href="{{ $go('boxes_ready', $slotKey) }}"><b>{{ $bn($f['ready']) }}</b><span>রেডি, নেওয়া বাকি</span></a>
                            <a class="dw-step" href="{{ $go('boxes_picked', $slotKey) }}"><b>{{ $bn($f['picked']) }}</b><span>পথে</span></a>
                            <a class="dw-step done" href="{{ $go('boxes_delivered', $slotKey) }}"><b>{{ $bn($f['delivered']) }}</b><span>পৌঁছেছে</span></a>
                        </div>
                        <div class="dw-bar">
                            <i style="width: {{ 100 * $f['delivered'] / $all }}%; background: #1e5b3f"></i>
                            <i style="width: {{ 100 * $f['picked'] / $all }}%; background: #2563eb"></i>
                            <i style="width: {{ 100 * $f['ready'] / $all }}%; background: #d97706"></i>
                        </div>
                        <div class="dw-note"><a class="n" href="{{ $go('boxes_cancelled', $slotKey) }}">বাতিল/ব্যর্থ {{ $bn($f['cancelled']) }}</a> · <a class="n" href="{{ $go('boxes_self', $slotKey) }}">নিজে নেবেন {{ $bn($f['self']) }}</a></div>
                    </div>
                @endforeach
            </div>

            <div class="dw-grid2">
                @if ($menus)
                    @foreach ($menus as $mSlot => $m)
                        <div class="dw-box">
                            <h5>{{ $m['label'] }}: আজ কী রান্না — জানিয়েছেন</h5>
                            <div class="big">{{ $bn($m['sent']) }} / {{ $bn($m['expected']) }} জন গৃহিণী</div>
                            @if (count($m['missing']))<a class="n" href="{{ $go('cooks_no_menu', $mSlot) }}">জানাননি {{ $bn(count($m['missing'])) }} জন — সবাইকে দেখুন</a>@endif
                            @if (count($m['missing']))
                                <ul>
                                    @foreach (array_slice($m['missing'], 0, 6) as $row)
                                        <li>❗ <a href="{{ \App\Filament\Support\Links::kitchen($row['kitchen']->id) }}">{{ $row['kitchen']->display_name }}</a> — {{ $bn($row['people']) }} জন গ্রাহক</li>
                                    @endforeach
                                    @if (count($m['missing']) > 6)<li>আরও {{ $bn(count($m['missing']) - 6) }} জন…</li>@endif
                                </ul>
                            @endif
                        </div>
                    @endforeach
                @endif

                @if ($money)
                    <div class="dw-box">
                        <h5>টাকা</h5>
                        <ul>
                            <li>{{ $isToday ? 'আজ' : 'গতকাল' }} আদায়: <a class="n" href="{{ $go('boxes_delivered') }}"><b>{{ $tk($money['collected']) }}</b></a></li>
                            <li>{{ $isToday ? 'আজ' : 'গতকাল' }} দাওয়াতের আয়: <a class="n" href="{{ $go('boxes_delivered') }}"><b>{{ $tk($money['revenue']) }}</b></a></li>
                            <li>এলাকা ম্যানেজারদের হাতে (সব জোন): <a class="n" href="{{ \App\Filament\Pages\DashboardList::link('managers') }}"><b>{{ $tk($money['cash_held']) }}</b></a></li>
                            <li>গৃহিণীদের পাওনা (সব জোন): <a class="n" href="{{ $money_url }}"><b>{{ $tk($money['cooks_due']) }}</b></a></li>
                        </ul>
                    </div>
                @endif

                @if ($tomorrow)
                    <div class="dw-box">
                        <h5>আগামীকাল</h5>
                        <a class="n big" href="{{ $go('customers_tomorrow') }}">{{ $bn($tomorrow['boxes']) }} বক্স (এখন পর্যন্ত)</a>
                        <ul>
                            <li><a class="n" href="{{ $go('customers_off_tomorrow') }}">খাবেন না বলেছেন বা বিরতিতে: {{ $bn($tomorrow['customers_off']) }} জন গ্রাহক</a></li>
                            <li><a class="n" href="{{ $go('cooks_off_tomorrow') }}">খাবার দেবেন না: {{ $bn($tomorrow['cooks_off']) }} জন গৃহিণী</a></li>
                        </ul>
                    </div>
                @endif
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
</div>
