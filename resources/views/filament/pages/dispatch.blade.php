@php($n = fn ($v) => \App\Models\Order::banglaDigits((string) $v))
<x-filament-panels::page>
    <style>
        .dawat-dispatch .muted { color: rgb(107 114 128); } .dark .dawat-dispatch .muted { color: rgb(156 163 175); }
        .dawat-trips { display: grid; gap: 12px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr)); }
        .dawat-trip-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
        .dawat-trip-head > div { min-width: 0; overflow-wrap: anywhere; }
        .dawat-trip-facts { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-top: 8px; font-size: .875rem; }
        .dawat-trip-rider { margin-top: 12px; font-size: .875rem; }
        .dawat-trip-pick { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 4px; }
        .dawat-trip-pick select { flex: 1 1 160px; min-width: 0; border-radius: .5rem; font-size: .875rem; }
    </style>
    <div class="dawat-dispatch" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;font-size:.875rem">
        <select wire:model.live="day" class="rounded-lg border-gray-300 text-sm dark:bg-gray-900">
            <option value="today">আজ</option>
            <option value="tomorrow">কাল</option>
        </select>
        <select wire:model.live="slot" class="rounded-lg border-gray-300 text-sm dark:bg-gray-900">
            <option value="">সব বেলা</option>
            @foreach ($slots as $k => $label)
                <option value="{{ $k }}">{{ $label }}</option>
            @endforeach
        </select>
        <span class="muted">প্রতিটা ট্রিপে ডেলিভারি ম্যান বেছে "ঠিক আছে" চাপুন। যে ট্রিপ আপনি ঠিক করবেন, তার প্রতিটা সফল ডেলিভারিতে আপনার আয় হবে।</span>
    </div>

    @if (empty($trips))
        <x-filament::section><p class="muted">এই দিনে কোনো ট্রিপ নেই।</p></x-filament::section>
    @else
        {{-- One card per trip: fits a phone (the old table ran off the screen, so the rider list and "ঠিক আছে" could not be reached). --}}
        <div class="dawat-dispatch dawat-trips">
            @foreach ($trips as $t)
                <x-filament::section wire:key="trip-{{ $t['key'] }}" compact>
                    <div class="dawat-trip-head">
                        <div>
                            <p style="font-weight:600">{{ $t['label'] }}</p>
                            @if ($t['area'])<p class="muted" style="font-size:.875rem">{{ $t['area'] }}</p>@endif
                        </div>
                        @if ($t['confirmed'])
                            <x-filament::badge color="success" style="flex-shrink:0">ঠিক করা @if ($t['by']) · {{ $t['by'] }} @endif</x-filament::badge>
                        @endif
                    </div>
                    <dl class="dawat-trip-facts">
                        <div><dt class="muted">বেলা</dt><dd>{{ $t['meal'] }}</dd></div>
                        <div><dt class="muted">প্লেট</dt><dd>{{ $n($t['plates']) }}</dd></div>
                        <div><dt class="muted">ডেলিভারি চার্জ</dt><dd>{{ \App\Support\BnDate::taka($t['delivery_paisa']) }}</dd></div>
                    </dl>
                    <div class="dawat-trip-rider">
                        <p class="muted">ডেলিভারি ম্যান</p>
                        @if ($t['moving'])
                            <p>{{ $t['rider'] ?? '—' }} <span class="muted">· রওনা হয়ে গেছে</span></p>
                        @else
                            <div class="dawat-trip-pick">
                                <select wire:model="pick.{{ $t['key'] }}" class="rounded-lg border-gray-300 dark:bg-gray-900">
                                    <option value="">বাছুন</option>
                                    @foreach ($t['riders'] as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                                <x-filament::button size="sm" wire:click="assign('{{ $t['key'] }}')" :color="$t['confirmed'] ? 'gray' : 'primary'">ঠিক আছে</x-filament::button>
                            </div>
                            @if (empty($t['riders']))<p class="muted" style="margin-top:4px">এই এলাকায় ডেলিভারি ম্যান নেই</p>@endif
                        @endif
                    </div>
                </x-filament::section>
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
