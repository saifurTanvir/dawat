@php($tk = fn (int $p) => ($p < 0 ? '− ' : '').\App\Support\BnDate::taka(abs($p)))
@php($m = \App\Support\MoneyProof::CHANNELS)
<x-filament-panels::page>
    <style>.dawat-cash th, .dawat-cash td { padding: 6px 10px 6px 0; text-align: left; } .dawat-cash .r { text-align: right; } .dawat-cash tbody tr { border-top: 1px solid rgb(229 231 235); } .dawat-cash .muted { color: rgb(107 114 128); }</style>
    {{-- F220 (owner, 18 Dec): Dawat's own cash and bKash. --}}
    <div class="flex flex-wrap gap-2">
        @foreach (['today' => 'আজ', 'week' => 'এই সপ্তাহ (রবি থেকে)', 'month' => 'এই মাস'] as $key => $label)
            <x-filament::button :color="$period === $key ? 'primary' : 'gray'" size="sm" wire:click="$set('period', '{{ $key }}')">{{ $label }}</x-filament::button>
        @endforeach
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($s['methods'] as $key => $row)
            <x-filament::section :heading="$m[$key]">
                <dl class="space-y-1 text-sm">
                    <div class="flex justify-between"><dt class="text-gray-500">শুরুতে ছিল</dt><dd>{{ $tk($row['open']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">এলো</dt><dd style="color:#15803d">+ {{ $tk($row['in']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">গেল</dt><dd style="color:#b91c1c">− {{ $tk($row['out']) }}</dd></div>
                    <div class="flex justify-between border-t pt-1 text-base font-semibold"><dt>এখন থাকার কথা</dt><dd>{{ $tk($row['close']) }}</dd></div>
                </dl>
            </x-filament::section>
        @endforeach
    </div>

    @if ($s['counts']->isNotEmpty())
        <x-filament::section heading="গুনে মেলানো">
            <table class="dawat-cash w-full text-sm">
                <thead><tr class="muted"><th>দিন</th><th></th><th class="r">গুনে পেলেন</th><th class="r">খাতায়</th><th class="r">তফাত</th></tr></thead>
                <tbody>
                    @foreach ($s['counts'] as $c)
                        <tr><td>{{ \App\Support\BnDate::day($c['on']) }}</td><td>{{ $m[$c['method']] }}</td><td class="r">{{ $tk($c['counted']) }}</td><td class="r">{{ $tk($c['book']) }}</td>
                            <td class="r" style="font-weight:600;color:{{ $c['diff'] === 0 ? '#15803d' : '#b91c1c' }}">{{ $c['diff'] === 0 ? 'মিলেছে' : $tk($c['diff']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <x-filament::section heading="লেনদেন" description="রাইডার/অপারেশন হেডের জমা, সরাসরি পাওয়া বিলের টাকা, গৃহিণী ও রাইডারকে দেওয়া টাকা নিজে থেকে আসে; খরচ আর অন্য আয় ওপরের বোতাম দিয়ে লিখুন।">
        @if ($s['lines']->isEmpty())
            <p class="text-sm text-gray-500">এই সময়ে কোনো লেনদেন নেই।</p>
        @else
            <table class="dawat-cash w-full text-sm">
                <thead><tr class="muted"><th>কখন</th><th>কী</th><th>কে/নোট</th><th>চ্যানেল · নম্বর</th><th class="r">এলো</th><th class="r">গেল</th></tr></thead>
                <tbody>
                    @foreach ($s['lines'] as $l)
                        <tr><td class="muted">{{ \App\Support\BnDate::dayTime($l['at']) }}</td><td>{{ $l['what'] }}</td><td>{{ $l['who'] }}</td><td class="muted">{{ $l['ref'] ?? $m[$l['method']] }}@foreach ($l['proof'] ?? [] as $i => $path) <a href="{{ route('money-proof', ['path' => $path]) }}" target="_blank" class="underline">ছবি {{ \App\Models\Order::banglaDigits((string) ($i + 1)) }}</a>@endforeach</td>
                            <td class="r" style="color:#15803d">{{ $l['in'] ? $tk($l['in']) : '' }}</td><td class="r" style="color:#b91c1c">{{ $l['out'] ? $tk($l['out']) : '' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
