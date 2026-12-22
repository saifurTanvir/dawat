@php
    $tk = fn ($paisa) => '৳'.\App\Models\Order::banglaDigits(number_format(round($paisa / 100)));
    $sections = \App\Models\MealDish::SECTIONS;
@endphp
<x-filament-panels::page>
    {{-- Filament's CSS has only its own classes, so this page styles itself. --}}
    <style>
        .meal-calc { display: grid; gap: 1.5rem; grid-template-columns: minmax(0, 1fr); }
        .meal-calc > * { min-width: 0; } /* a phone: nothing wider than the screen */
        @media (min-width: 1280px) { .meal-calc { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; } .meal-calc-result { position: sticky; top: 5rem; } }
        .meal-calc table { width: 100%; font-size: .875rem; border-collapse: collapse; }
        .meal-calc td { padding: .4rem 0; border-bottom: 1px solid rgb(229 231 235 / .7); }
        .meal-calc td.num { text-align: right; white-space: nowrap; padding-left: 1rem; }
        .meal-calc .muted { color: rgb(107 114 128); }
        .meal-calc .total td { font-weight: 600; border-bottom: 0; }
        .meal-calc .box { margin-top: 1rem; padding: 1rem; border-radius: .75rem; background: rgb(243 244 246 / .7); }
        .dark .meal-calc .box { background: rgb(255 255 255 / .05); }
        .meal-calc .big { font-size: 1.6rem; font-weight: 700; line-height: 1.2; }
        .meal-calc dl { display: grid; grid-template-columns: 1fr auto; gap: .25rem 1rem; margin-top: .5rem; font-size: .875rem; }
        .meal-calc dd { text-align: right; }
        .meal-calc .good { color: rgb(22 163 74); font-weight: 600; }
        .meal-calc .bad { color: rgb(220 38 38); font-weight: 600; }
        .meal-calc .stack > * + * { margin-top: 1rem; }
    </style>

    <div class="meal-calc">
        <div class="stack">
            {{ $this->plateForm }}
            <form wire:submit="saveSettings" class="stack">
                {{ $this->settingsForm }}
                <x-filament::button type="submit" color="gray">নিয়ম রাখুন</x-filament::button>
            </form>
        </div>

        <div class="meal-calc-result">
            <x-filament::section heading="হিসাব" description="বাজারদর থেকে এক প্লেটের খরচ, আর কোন দামে কে কত পায়।">
                @if (empty($quote['lines']))
                    <p class="muted">বাম পাশে প্লেটে খাবার বাছুন।</p>
                @else
                    <table>
                        <tbody>
                            @foreach ($quote['lines'] as $line)
                                <tr><td><span class="muted">{{ $sections[$line['section']] ?? '' }}:</span> {{ $line['name'] }}</td><td class="num">{{ $tk($line['cost_paisa']) }}</td></tr>
                            @endforeach
                            <tr><td class="muted">গ্যাস</td><td class="num">{{ $tk($quote['gas_paisa']) }}</td></tr>
                            <tr class="total"><td>এক প্লেট রাঁধতে খরচ @if ($quote['oil'])<span class="muted">({{ $quote['oil']['name'] }})</span>@endif</td><td class="num">{{ $tk($quote['cost_paisa']) }}</td></tr>
                        </tbody>
                    </table>

                    @foreach (array_filter(['প্রস্তাবিত দাম' => $quote['suggested'], 'নিজের দাম' => $quote['mine']]) as $heading => $v)
                        <div class="box">
                            <div class="muted">{{ $heading }}</div>
                            <div class="big">{{ $tk($v['price_paisa']) }}</div>
                            <dl>
                                <dt class="muted">দাওয়াতের ফি</dt><dd>− {{ $tk($v['fee_paisa']) }}</dd>
                                @if (! empty($v['box_paisa']))
                                    <dt class="muted">খাবারের বক্সের ভাগ</dt><dd>− {{ $tk($v['box_paisa']) }}</dd>
                                @endif
                                <dt class="muted">গৃহিণী পাবেন</dt><dd>{{ $tk($v['cook_paisa']) }}</dd>
                                <dt class="muted">বাজার খরচের পর হাতে থাকে</dt><dd class="{{ $v['keep_paisa'] < 0 ? 'bad' : 'good' }}">{{ $tk($v['keep_paisa']) }}</dd>
                                <dt class="muted">গ্রাহক দেখবেন (ডেলিভারি আর বক্সসহ)</dt><dd>{{ $tk($v['customer_paisa']) }}</dd>
                            </dl>
                        </div>
                    @endforeach
                    <p class="muted" style="margin-top: .75rem; font-size: .75rem">প্রস্তাবিত দামে গৃহিণীর হাতে থাকে অন্তত {{ $tk($quote['profit_paisa']) }} (পরিশ্রম ও লাভ)।</p>
                @endif
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
