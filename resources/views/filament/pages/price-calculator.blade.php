@php
    // Paisa (float) → "৳১০.৬"; whole taka drop the decimal.
    $tk = function (float $paisa): string {
        $t = round($paisa / 100, 1);
        $s = (abs($t - round($t)) < 0.05 ? number_format(round($t)) : number_format($t, 1));

        return ($t < 0 ? '−' : '').'৳'.\App\Models\Order::banglaDigits(ltrim($s, '-'));
    };
    $n = fn ($v) => \App\Models\Order::banglaDigits(number_format((float) $v));
    $pct = fn (float $r) => \App\Models\Order::banglaDigits((string) round($r * 100)).'%';
@endphp
<x-filament-panels::page>
    <div class="dawat-calc">
        <style>.dawat-calc th, .dawat-calc td { padding: 6px 10px 6px 0; text-align: right; white-space: nowrap; } .dawat-calc th:first-child, .dawat-calc td:first-child { text-align: left; } .dawat-calc tbody tr { border-top: 1px solid rgb(229 231 235); } .dawat-calc .muted { color: rgb(107 114 128); } .dawat-calc .net { font-weight: 600; } .dawat-calc .bad { color: rgb(220 38 38); } .dawat-calc .good { color: rgb(22 163 74); } .dawat-calc-grid { display: grid; gap: 1.5rem; } @media (min-width: 1280px) { .dawat-calc-grid { grid-template-columns: minmax(0, 5fr) minmax(0, 6fr); align-items: start; } .dawat-calc-results { order: 2; position: sticky; top: 5rem; max-height: calc(100vh - 6rem); overflow-y: auto; } }</style>

        {{-- Wide screens: settings on the left, results stay in view on the right. Phones: results first. --}}
        <div class="dawat-calc-grid">
        <div class="dawat-calc-results">

        <x-filament::section heading="প্ল্যানগুলো পাশাপাশি" description="নিচের সেটিংস বদলালেই হিসাব বদলায়। এটা শুধু হিসাব — অ্যাপে কারও ফি বদলায় না; আসল ফি “গৃহিণীর ফি ও কাটা” আর এলাকার ডেলিভারি চার্জে।">
            @if (empty($result['plans']))
                <p class="text-sm text-gray-500">কোনো প্ল্যান নেই — নিচে “প্ল্যান যোগ করুন”।</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-gray-500"><th>প্ল্যান</th><th>প্লেটে গড় নিট</th><th>ব্রেক-ইভেন (দিনে প্লেট)</th><th>দিনে {{ $n($result['plates_per_day']) }} প্লেটে মাসে</th></tr></thead>
                        <tbody>
                            @foreach ($result['plans'] as $plan)
                                <tr>
                                    <td class="font-medium">{{ $plan['name'] }}</td>
                                    <td class="net {{ $plan['avg_net'] < 0 ? 'bad' : '' }}">{{ $tk($plan['avg_net']) }}</td>
                                    <td>{{ $plan['breakeven_per_day'] === null ? 'কখনো না' : $n($plan['breakeven_per_day']) }}</td>
                                    <td class="net {{ $plan['monthly_profit'] < 0 ? 'bad' : 'good' }}">{{ $plan['monthly_profit'] < 0 ? 'ক্ষতি ' : 'লাভ ' }}{{ $tk(abs($plan['monthly_profit'])) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs muted">মাসের খরচ {{ $tk($result['monthly']) }}, মাসে {{ $n($result['days']) }} দিন। গড় = ওপরের পরীক্ষার দামগুলোর গড়।</p>
            @endif
        </x-filament::section>

        @foreach ($result['plans'] as $plan)
            <x-filament::section :heading="$plan['name']" collapsible class="mt-6">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-gray-500">
                                <th>গৃহিণীর দাম</th><th>কাস্টমার দেবেন</th><th>বাড়তি</th><th>গৃহিণী পাবেন</th><th>রাইডার</th><th>দাওয়াতের ভাগ</th>
                                @foreach ($plan['rows'][0]['items'] ?? [] as $item)<th>− {{ $item['name'] }}</th>@endforeach
                                <th>দাওয়াতের নিট</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan['rows'] as $row)
                                <tr>
                                    <td class="font-medium">{{ $tk($row['food']) }}</td>
                                    <td>{{ $tk($row['customer']) }}@if ($row['rounding'] > 0.5) <span class="muted text-xs">(রাউন্ডে +{{ $tk($row['rounding']) }})</span>@endif</td>
                                    <td class="muted">{{ $pct($row['markup']) }}</td>
                                    <td>{{ $tk($row['cook_gets']) }} <span class="muted text-xs">(−{{ $tk($row['cook_cut']) }})</span></td>
                                    <td>{{ $tk($row['rider']) }}</td>
                                    <td class="{{ $row['dawat'] < 0 ? 'bad' : '' }}">{{ $tk($row['dawat']) }}</td>
                                    @foreach ($row['items'] as $item)<td class="muted">{{ $tk($item['amount']) }}</td>@endforeach
                                    <td class="net {{ $row['net'] < 0 ? 'bad' : '' }}">{{ $tk($row['net']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs muted">কাস্টমার দেবেন = গৃহিণীর দাম + যোগ (রাউন্ড করে)। দাওয়াতের ভাগ = গৃহিণীর কাটা + কাস্টমারের বাড়তি − রাইডার। তারপর খরচের আইটেমগুলো ক্রমে কাটা।</p>
            </x-filament::section>
        @endforeach

        </div>
        <div class="dawat-calc-form">
            {{ $this->form }}
        </div>
        </div>
    </div>
</x-filament-panels::page>
