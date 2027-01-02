@php($tk = fn (int $p) => ($p < 0 ? '− ' : '').\App\Support\BnDate::taka(abs($p)))
@php($b = $s['budget'])
<x-filament-panels::page>
    <style>
        .dw-ob th, .dw-ob td { padding: 6px 10px 6px 0; text-align: left; white-space: nowrap; }
        .dw-ob .r { text-align: right; }
        .dw-ob tbody tr { border-top: 1px solid rgb(229 231 235); }
        .dw-ob .muted { color: rgb(107 114 128); }
        .dw-ob input { width: 7rem; text-align: right; border: 1px solid rgb(209 213 219); border-radius: 6px; padding: 2px 6px; background: transparent; }
        .dw-ob .over { color: #b91c1c; font-weight: 600; }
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
        <div class="overflow-x-auto">
            <table class="dw-ob text-sm">
                <thead>
                    <tr class="muted"><th>খাত</th>
                        @foreach ($b['months'] as $m)<th class="r">{{ \App\Support\OwnerBooks::monthName($m) }}</th>@endforeach
                        <th class="r">মোট পরিকল্পনা</th></tr>
                </thead>
                <tbody>
                    @php($colPlan = [])
                    @php($colSpent = [])
                    @foreach ($plan as $i => $row)
                        @php($cat = $row['category'])
                        @php($rowPlan = 0)
                        <tr>
                            <td>{{ $cat }}</td>
                            @foreach ($b['months'] as $m)
                                @php($planned = \App\Support\OwnerBooks::paisa($row['cells'][$m] ?? '') ?? 0)
                                @php($spent = $b['spent'][$cat][$m] ?? 0)
                                @php($rowPlan += $planned)
                                @php($colPlan[$m] = ($colPlan[$m] ?? 0) + $planned)
                                @php($colSpent[$m] = ($colSpent[$m] ?? 0) + $spent)
                                <td class="r">
                                    <input type="text" inputmode="numeric" wire:model.blur="plan.{{ $i }}.cells.{{ $m }}" wire:key="plan-{{ $i }}-{{ $m }}" placeholder="—" aria-label="{{ $cat }}, {{ \App\Support\OwnerBooks::monthName($m) }}">
                                    <div class="text-xs {{ $planned > 0 && $spent > $planned ? 'over' : 'muted' }}">খরচ {{ $tk($spent) }}</div>
                                </td>
                            @endforeach
                            <td class="r font-semibold">{{ $tk($rowPlan) }}</td>
                        </tr>
                    @endforeach
                    <tr class="font-semibold">
                        <td>মোট</td>
                        @foreach ($b['months'] as $m)
                            <td class="r">{{ $tk($colPlan[$m] ?? 0) }}<div class="text-xs {{ ($colPlan[$m] ?? 0) > 0 && ($colSpent[$m] ?? 0) > ($colPlan[$m] ?? 0) ? 'over' : 'muted' }}">খরচ {{ $tk($colSpent[$m] ?? 0) }}</div></td>
                        @endforeach
                        <td class="r">{{ $tk(array_sum($colPlan)) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2">
            <x-filament::button wire:click="saveBudget">বাজেট রাখুন</x-filament::button>
            <x-filament::button color="gray" wire:click="addMonth">পরের মাস যোগ করুন</x-filament::button>
            <input type="text" wire:model="newCategory" wire:keydown.enter="addCategory" placeholder="নতুন খাতের নাম" class="text-sm" style="border:1px solid rgb(209 213 219);border-radius:6px;padding:4px 8px;background:transparent">
            <x-filament::button color="gray" wire:click="addCategory">খাত যোগ করুন</x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section heading="সব লেনদেন" description="ওপরের বোতাম দিয়ে খরচ বা আয় লিখুন; কোনো লাইনে ভুল থাকলে বদলান বা মুছুন।">
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
