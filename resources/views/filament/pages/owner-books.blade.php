@php($tk = fn (int $p) => ($p < 0 ? '− ' : '').\App\Support\BnDate::taka(abs($p)))
@php($b = $s['budget'])
<x-filament-panels::page>
    <style>
        .dw-ob { border-collapse: separate; border-spacing: 0; font-variant-numeric: tabular-nums; }
        .dw-ob th, .dw-ob td { padding: 8px 12px 8px 0; text-align: left; white-space: nowrap; vertical-align: top; }
        .dw-ob thead th { font-weight: 500; font-size: .8125rem; color: var(--gray-500); padding-bottom: 10px; border-bottom: 1px solid var(--gray-200); }
        .dw-ob tbody td { border-bottom: 1px solid var(--gray-100); }
        .dark .dw-ob thead th { color: var(--gray-400); border-color: rgb(255 255 255 / .1); }
        .dark .dw-ob tbody td { border-color: rgb(255 255 255 / .06); }
        .dw-ob .r { text-align: right; }
        .dw-ob .muted { color: var(--gray-500); }
        .dw-ob .over { color: var(--danger-600, #b91c1c); font-weight: 600; }
        .dark .dw-ob .over { color: var(--danger-400, #f87171); }
        .dw-ob .cat { font-weight: 500; padding-top: 14px; }
        .dw-ob tr.total td { font-weight: 600; border-bottom: 0; padding-top: 12px; }
        /* Budget grid: keep the category column in view while the months scroll. */
        .dw-grid-wrap { overflow-x: auto; margin: 0 -4px; padding: 0 4px; }
        .dw-grid th.cat, .dw-grid td.cat, .dw-grid th:first-child { position: sticky; left: 0; z-index: 1; background: #fff; min-width: 10.5rem; }
        .dark .dw-grid th.cat, .dark .dw-grid td.cat, .dark .dw-grid th:first-child { background: var(--gray-900); }
        .dw-grid .cell { min-width: 5.75rem; }
        .dw-grid input.dw-in { display: block; width: 100%; box-sizing: border-box; text-align: right; font: inherit; font-size: .875rem;
            border: 1px solid var(--gray-300); border-radius: 8px; padding: 5px 9px; background: #fff; color: inherit; }
        .dw-grid input.dw-in:focus { outline: 2px solid var(--primary-500); outline-offset: -1px; border-color: transparent; }
        .dark .dw-grid input.dw-in { border-color: rgb(255 255 255 / .12); background: rgb(255 255 255 / .04); }
        .dw-grid .spent { font-size: .75rem; margin-top: 3px; text-align: right; }
        .dw-side input.dw-in { width: 12rem; text-align: left; }
    </style>

    {{-- F267: only the owner's account opens this page. --}}
    <p class="text-sm text-gray-500">🔒 এই পাতা শুধু আপনি দেখেন — অন্য অ্যাডমিন বা স্টাফ এটা দেখতে পান না, আর এখানকার বদল কাজের ইতিহাসেও যায় না।</p>

    <div class="grid gap-4 md:grid-cols-3">
        <x-filament::section heading="মোট আয়"><p class="text-2xl font-semibold" style="color:#15803d">{{ $tk($s['income']) }}</p></x-filament::section>
        <x-filament::section heading="মোট খরচ"><p class="text-2xl font-semibold" style="color:#b91c1c">{{ $tk($s['expense']) }}</p></x-filament::section>
        <x-filament::section heading="লাভ / (ক্ষতি)"><p class="text-2xl font-semibold" style="color:{{ $s['balance'] < 0 ? '#b91c1c' : '#15803d' }}">{{ $tk($s['balance']) }}</p></x-filament::section>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        <x-filament::section heading="খাত অনুযায়ী খরচ">
            @if ($s['categories']->isEmpty())
                <p class="text-sm text-gray-500">এখনো কোনো খরচ লেখা হয়নি।</p>
            @else
                <table class="dw-ob w-full text-sm">
                    <tbody>
                        @foreach ($s['categories'] as $cat => $p)
                            <tr><td>{{ $cat }}</td><td class="r">{{ $tk($p) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section heading="মাস অনুযায়ী">
            @if ($s['months']->isEmpty())
                <p class="text-sm text-gray-500">এখনো কিছু লেখা হয়নি।</p>
            @else
                <table class="dw-ob w-full text-sm">
                    <thead><tr class="muted"><th>মাস</th><th class="r">আয়</th><th class="r">খরচ</th><th class="r">লাভ / (ক্ষতি)</th></tr></thead>
                    <tbody>
                        @foreach ($s['months'] as $m)
                            <tr><td>{{ \App\Support\OwnerBooks::monthName($m['month']) }}</td><td class="r" style="color:#15803d">{{ $tk($m['income']) }}</td>
                                <td class="r" style="color:#b91c1c">{{ $tk($m['expense']) }}</td><td class="r">{{ $tk($m['income'] - $m['expense']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-filament::section>
    </div>

    <x-filament::section heading="মাসের বাজেট" description="প্রতি মাসে কোন খাতে কত খরচের পরিকল্পনা (ঘরে টাকা লিখুন), আর নিচে ছোট করে সেই মাসে আসলে কত খরচ হলো। পরিকল্পনার চেয়ে বেশি হলে লাল।">
        <div class="dw-grid-wrap">
            <table class="dw-ob dw-grid text-sm">
                <thead>
                    <tr><th>খাত</th>
                        @foreach ($b['months'] as $m)<th class="r cell">{{ \App\Support\OwnerBooks::monthName($m) }}</th>@endforeach
                        <th class="r">মোট পরিকল্পনা</th></tr>
                </thead>
                <tbody>
                    @php($colPlan = [])
                    @php($colSpent = [])
                    @foreach ($plan as $i => $row)
                        @php($cat = $row['category'])
                        @php($rowPlan = 0)
                        <tr>
                            <td class="cat">{{ $cat }}</td>
                            @foreach ($b['months'] as $m)
                                @php($planned = \App\Support\OwnerBooks::paisa($row['cells'][$m] ?? '') ?? 0)
                                @php($spent = $b['spent'][$cat][$m] ?? 0)
                                @php($rowPlan += $planned)
                                @php($colPlan[$m] = ($colPlan[$m] ?? 0) + $planned)
                                @php($colSpent[$m] = ($colSpent[$m] ?? 0) + $spent)
                                <td class="cell">
                                    <input class="dw-in" type="text" inputmode="numeric" wire:model.blur="plan.{{ $i }}.cells.{{ $m }}" wire:key="plan-{{ $i }}-{{ $m }}" placeholder="—" aria-label="{{ $cat }}, {{ \App\Support\OwnerBooks::monthName($m) }}">
                                    <div class="spent {{ $planned > 0 && $spent > $planned ? 'over' : 'muted' }}">খরচ {{ $tk($spent) }}</div>
                                </td>
                            @endforeach
                            <td class="r cell" style="padding-top:14px;font-weight:600">{{ $tk($rowPlan) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total">
                        <td class="cat">মোট</td>
                        @foreach ($b['months'] as $m)
                            <td class="r">{{ $tk($colPlan[$m] ?? 0) }}<div class="spent {{ ($colPlan[$m] ?? 0) > 0 && ($colSpent[$m] ?? 0) > ($colPlan[$m] ?? 0) ? 'over' : 'muted' }}">খরচ {{ $tk($colSpent[$m] ?? 0) }}</div></td>
                        @endforeach
                        <td class="r">{{ $tk(array_sum($colPlan)) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="dw-grid dw-side" style="margin-top:16px;display:flex;flex-wrap:wrap;align-items:center;gap:8px">
            <x-filament::button wire:click="saveBudget">বাজেট রাখুন</x-filament::button>
            <x-filament::button color="gray" wire:click="addMonth">পরের মাস যোগ করুন</x-filament::button>
            <input class="dw-in" type="text" wire:model="newCategory" wire:keydown.enter="addCategory" placeholder="নতুন খাতের নাম">
            <x-filament::button color="gray" wire:click="addCategory">খাত যোগ করুন</x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section heading="সব লেনদেন" description="ওপরের বোতাম দিয়ে খরচ বা আয় লিখুন; কোনো লাইনে ভুল থাকলে বদলান বা মুছুন।">
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
