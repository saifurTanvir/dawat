@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
<x-filament-widgets::widget>
    <style>
        .dw-pc { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 18px; padding: 12px 16px; border-radius: 12px; border: 1px solid rgba(128, 128, 128, .25); background: rgba(30, 91, 63, .06); }
        .dw-pc a { text-decoration: none; color: inherit; }
        .dw-pc .t { font-weight: 700; }
        .dw-pc b { font-size: 1.35rem; }
        .dw-pc .warn b, .dw-pc .warn { color: #b8322a; }
        .dw-pc a:hover { text-decoration: underline; }
    </style>
    <div class="dw-pc">
        <a href="{{ $pairsUrl }}" class="t">🔗 গ্রাহক–গৃহিণী জুটি</a>
        <a href="{{ $pairsUrl }}"><b>{{ $bn($c['pairs']) }}</b> জুটি · {{ $bn($c['cooks']) }} জন গৃহিণী</a>
        <a href="{{ $unpairedUrl }}" class="{{ $c['unpaired'] ? 'warn' : '' }}"><b>{{ $bn($c['unpaired']) }}</b> জন গ্রাহকের এখনো গৃহিণী নেই</a>
        <a href="{{ $pairsUrl }}" style="margin-left: auto; font-weight: 600">সব দেখুন →</a>
    </div>
</x-filament-widgets::widget>
