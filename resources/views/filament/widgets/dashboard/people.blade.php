@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
@php($go = fn (string $list) => \App\Filament\Pages\DashboardList::link($list, $zone, $day))
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">মানুষ — {{ $zoneName }}</x-slot>
        <x-slot name="description">যেকোনো সংখ্যায় চাপ দিলে সেই মানুষদের তালিকা — সেখান থেকেই কল, WhatsApp বা রিমার্কস।</x-slot>
        <style>
            .dw-pp { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 10px; }
            .dw-pp .card { border: 1px solid rgba(128, 128, 128, .25); border-radius: 12px; padding: 12px; }
            .dw-pp .lbl { font-size: .8rem; opacity: .7; font-weight: 600; }
            .dw-pp a.big { display: inline-block; font-size: 1.7rem; font-weight: 700; line-height: 1.3; text-decoration: none; color: inherit; }
            .dw-pp a.big:hover { color: #1e5b3f; }
            .dw-pp .chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
            .dw-pp .chips a, .dw-pp .chips span { font-size: .78rem; padding: 3px 9px; border-radius: 99px; background: rgba(128, 128, 128, .1); text-decoration: none; color: inherit; }
            .dw-pp .chips a:hover { background: rgba(30, 91, 63, .15); }
            .dw-pp .chips a.warn { background: rgba(217, 119, 6, .16); }
        </style>
        <div class="dw-pp">
            <div class="card">
                <div class="lbl">গৃহিণী</div>
                <a class="big" href="{{ $go('cooks') }}">{{ $bn($p['cooks']) }}</a>
                <div class="chips">
                    <a class="{{ $p['cooks_pending'] ? 'warn' : '' }}" href="{{ $go('cooks_pending') }}">অনুমোদনের অপেক্ষায় {{ $bn($p['cooks_pending']) }}</a>
                    <a href="{{ $go('cooks_new') }}">এ সপ্তাহে নতুন {{ $bn($p['cooks_new']) }}</a>
                </div>
            </div>
            <div class="card">
                <div class="lbl">নিয়মিত গ্রাহক</div>
                <a class="big" href="{{ $go('customers') }}">{{ $bn($p['customers']) }}</a>
                <div class="chips">
                    <a href="{{ $go('customers_paused') }}">আজ বিরতিতে {{ $bn($p['customers_paused']) }}</a>
                    <a class="{{ $p['customers_waiting'] ? 'warn' : '' }}" href="{{ $go('customers_waiting') }}">গৃহিণী খোঁজা বাকি {{ $bn($p['customers_waiting']) }}</a>
                    <a href="{{ $go('customers_new') }}">এ সপ্তাহে নতুন {{ $bn($p['customers_new']) }}</a>
                </div>
            </div>
            <div class="card">
                <div class="lbl">এলাকা ম্যানেজার</div>
                <a class="big" href="{{ $go('managers') }}">{{ $bn($p['managers']) }}</a>
                <div class="chips">
                    <a href="{{ $go('managers_today') }}">{{ $day ? 'গতকাল' : 'আজ' }} বক্স নিয়ে কাজ করছেন {{ $bn($p['managers_today']) }}</a>
                </div>
            </div>
            @foreach ($cap as $slot => $c)
                <div class="card">
                    <div class="lbl">{{ $c['label'] }} — আরও নেওয়া যাবে</div>
                    <a class="big" href="{{ $go('cooks') }}" style="color: {{ $c['free'] === 0 ? '#dc2626' : ($c['free'] < 5 ? '#d97706' : 'inherit') }}">{{ $bn($c['free']) }} প্লেট</a>
                    <div class="chips">
                        <span>গৃহিণীরা দেন {{ $bn($c['capacity']) }}</span>
                        <a href="{{ $go('customers') }}">নিয়মিত গ্রাহকের জন্য ধরা {{ $bn($c['booked']) }}</a>
                    </div>
                </div>
            @endforeach
            @if ($zone === null)
                <div class="card">
                    <div class="lbl">চালু জোন</div>
                    <a class="big" href="#dw-zones">{{ $bn($p['zones_live']) }}</a>
                    <div class="chips"><span>যেখানে গৃহিণী বা গ্রাহক আছেন — নিচে জোনের হিসাব</span></div>
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
