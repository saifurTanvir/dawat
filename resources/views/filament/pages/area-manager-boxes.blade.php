@php($n = fn (int $v) => \App\Models\Order::banglaDigits((string) $v))
<x-filament-panels::page>
    <style>.dawat-box th, .dawat-box td { padding: 6px 12px 6px 0; text-align: left; } .dawat-box .r { text-align: right; } .dawat-box .muted { color: rgb(107 114 128); }</style>
    <p class="text-sm text-gray-500">বক্স এককালীন। এলাকা ম্যানেজারকে দেওয়া বক্স থেকে প্রতিটা তোলা প্লেটে একটা করে খরচ হয় (প্রথম বক্স দেওয়ার দিন থেকে)। বাকি = দেওয়া − খরচ; এর মধ্যে কিছু গৃহিণীদের কাছে রাখা থাকে।</p>

    @forelse ($rows as $row)
        <x-filament::section :heading="$row['shahidar']->name.' · '.$row['shahidar']->phone">
            <div class="mb-2">{{ ($this->giveBoxesAction)(['shahidar' => $row['shahidar']->id]) }}</div>
            <table class="dawat-box w-full text-sm">
                <tbody>
                    <tr><td>মোট দেওয়া</td><td class="r" style="font-weight:600">{{ $n($row['given']) }}টা</td></tr>
                    <tr><td>খরচ (তোলা প্লেট)</td><td class="r">{{ $n($row['used']) }}টা</td></tr>
                    <tr><td>বাকি</td><td class="r" style="font-weight:700;color:{{ $row['left'] < 0 ? 'rgb(185 28 28)' : 'inherit' }}">{{ $row['left'] < 0 ? 'হিসাবের চেয়ে '.$n(-$row['left']).'টা বেশি খরচ' : $n($row['left']).'টা' }}</td></tr>
                    <tr><td class="muted">এর মধ্যে গৃহিণীদের কাছে রেখে এসেছেন (মোট)</td><td class="r muted">{{ $n($row['at_cooks']) }}টা</td></tr>
                </tbody>
            </table>

            @if ($row['months']->isNotEmpty())
                <p class="mt-3 font-semibold">মাসে কত প্লেট (খরচ হওয়া বক্স)</p>
                <table class="dawat-box w-full text-sm">
                    <tbody>
                        @foreach ($row['months'] as $m)
                            <tr><td>{{ $m['label'] }}</td><td class="r">{{ $n($m['plates']) }}টা</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if ($row['entries']->isNotEmpty())
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer muted">কবে কত দেওয়া হয়েছে</summary>
                    <ul class="mt-1">
                        @foreach ($row['entries'] as $e)
                            <li>{{ $e->given_at->timezone('Asia/Dhaka')->format('j M Y, g:i A') }} — {{ $n($e->boxes) }}টা @if ($e->giver) · {{ $e->giver->name }} @endif @if ($e->note) · {{ $e->note }} @endif</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </x-filament::section>
    @empty
        <p class="text-sm text-gray-500">কোনো এলাকা ম্যানেজার নেই।</p>
    @endforelse
</x-filament-panels::page>
