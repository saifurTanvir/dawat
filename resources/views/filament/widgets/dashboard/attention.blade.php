{{-- F149: only shown when something needs someone today. --}}
<div wire:poll.60s>
@if (count($items))
<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger">
        <x-slot name="heading">এখনই দেখুন ({{ \App\Models\Order::banglaDigits(count($items)) }})</x-slot>
        <style>
            .dw-att { display: grid; gap: 8px; }
            .dw-att a, .dw-att div.row { display: block; padding: 10px 12px; border-radius: 10px; border: 1px solid rgba(220, 38, 38, .25); background: rgba(220, 38, 38, .05); text-decoration: none; color: inherit; }
            .dw-att a:hover { background: rgba(220, 38, 38, .1); }
            .dw-att .t { font-weight: 600; }
            .dw-att .d { font-size: .85rem; opacity: .75; margin-top: 2px; }
            .dw-att .k { font-size: .75rem; font-weight: 600; padding: 1px 8px; border-radius: 99px; background: rgba(220, 38, 38, .12); margin-right: 6px; }
        </style>
        @php($kinds = ['menu' => 'মেনু আসেনি', 'late' => 'নিতে দেরি', 'nocode' => 'কোড ছাড়া', 'cash' => 'হাতে টাকা', 'off' => 'কাল বন্ধ'])
        <div class="dw-att">
            @foreach ($items as $i)
                @if ($i['url'])
                    <a href="{{ $i['url'] }}">
                        <div class="t"><span class="k">{{ $kinds[$i['kind']] ?? '' }}</span>{{ $i['title'] }}</div>
                        <div class="d">{{ $i['detail'] }}</div>
                    </a>
                @else
                    <div class="row">
                        <div class="t"><span class="k">{{ $kinds[$i['kind']] ?? '' }}</span>{{ $i['title'] }}</div>
                        <div class="d">{{ $i['detail'] }}</div>
                    </div>
                @endif
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
@endif
</div>
