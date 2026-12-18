@php($totals = $this->stageTotals())
@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
@php($adjs = $this->openAdjustments())
<x-filament-panels::page>
    <style>
        .dw-mc { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
        .dw-mc div { border: 1px solid rgba(128, 128, 128, .25); border-radius: 12px; padding: 10px 12px; }
        .dw-mc b { display: block; font-size: 1.15rem; }
        .dw-mc small { opacity: .7; }
        .dw-arrow { font-size: .85rem; opacity: .75; }
        .dw-adj { width: 100%; font-size: .875rem; border-collapse: collapse; }
        .dw-adj td, .dw-adj th { padding: 6px 8px; border-bottom: 1px solid rgba(128, 128, 128, .2); text-align: left; }
    </style>

    <p class="dw-arrow">টাকার পথ: গ্রাহক → রাইডার → অপারেশন হেড → দাওয়াতের ক্যাশবাক্স → গৃহিণী ও রাইডারের পারিশ্রমিক। নিচে যেকোনো বক্সের ঘরে চাপ দিয়ে এক ধাপ আগে বা পিছে নিন; পিছে নিলে কারণ লাগবে। টাকা দেওয়া হয়ে গেলে এডিটের তফাত "সমন্বয়" হয়ে পরের বার মিটবে।</p>

    <div class="dw-mc">
        @foreach ($totals as $k => $s)
            <div>
                <small>{{ $s['label'] }}</small>
                <b>{{ \App\Support\BnDate::taka($s['paisa']) }}</b>
                @if ($s['n'])<small>{{ $bn($s['n']) }}টা{{ $k === 'adjust' ? '' : ' বক্স' }}</small>@endif
            </div>
        @endforeach
    </div>

    @if ($adjs->isNotEmpty())
        <x-filament::section heading="সমন্বয় — এখনো মেটেনি" collapsible>
            <p class="text-sm text-gray-500" style="margin-bottom:8px">গৃহিণী ও রাইডারের সমন্বয় পরের টাকা দেওয়ার সময় নিজে থেকেই যোগ/বাদ হবে। গ্রাহকের সমন্বয় (ফেরত বা বাড়তি নেওয়া) হাতে মিটিয়ে "মিটিয়েছি" চাপুন।</p>
            <table class="dw-adj">
                <tr><th>কার</th><th>কে</th><th>টাকা</th><th>কেন</th><th></th></tr>
                @foreach ($adjs as $a)
                    <tr>
                        <td>{{ \App\Models\MoneyAdjustment::PARTIES[$a->party] ?? $a->party }}</td>
                        <td>{{ $a->partyName() }}</td>
                        <td style="color: {{ $a->amount_paisa < 0 ? '#b91c1c' : '#15803d' }}">{{ $a->amount_paisa < 0 ? '−' : '+' }} {{ \App\Support\BnDate::taka(abs($a->amount_paisa)) }}
                            <br><small style="opacity:.7">{{ $a->amount_paisa < 0 ? 'দাওয়াত পাবে' : 'দাওয়াত দেবে' }}</small></td>
                        <td>{{ $a->reason }}</td>
                        <td>{{ ($this->settleAdjustmentAction)(['id' => $a->id]) }}</td>
                    </tr>
                @endforeach
            </table>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
