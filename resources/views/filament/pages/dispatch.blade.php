@php($n = fn ($v) => \App\Models\Order::banglaDigits((string) $v))
<x-filament-panels::page>
    <style>.dawat-dispatch td, .dawat-dispatch th { padding: 8px 10px 8px 0; text-align: left; vertical-align: top; } .dawat-dispatch .muted { color: rgb(107 114 128); }</style>
    <div class="flex flex-wrap gap-3 items-center text-sm">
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
        <x-filament::section>
            <table class="dawat-dispatch w-full text-sm">
                <thead><tr class="muted"><th>ট্রিপ</th><th>বেলা</th><th>প্লেট</th><th>ডেলিভারি চার্জ</th><th>ডেলিভারি ম্যান</th><th></th></tr></thead>
                <tbody>
                    @foreach ($trips as $t)
                        <tr wire:key="trip-{{ $t['key'] }}" style="border-top: 1px solid rgb(229 231 235)">
                            <td><span style="font-weight:600">{{ $t['label'] }}</span>@if ($t['area'])<br><span class="muted">{{ $t['area'] }}</span>@endif</td>
                            <td>{{ $t['meal'] }}</td>
                            <td>{{ $n($t['plates']) }}</td>
                            <td>{{ \App\Support\BnDate::taka($t['delivery_paisa']) }}</td>
                            <td>
                                @if ($t['moving'])
                                    {{ $t['rider'] ?? '—' }} <span class="muted">· রওনা হয়ে গেছে</span>
                                @else
                                    <select wire:model="pick.{{ $t['key'] }}" class="rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                                        <option value="">বাছুন</option>
                                        @foreach ($t['riders'] as $id => $name)
                                            <option value="{{ $id }}">{{ $name }}</option>
                                        @endforeach
                                    </select>
                                    @if (empty($t['riders']))<br><span class="muted">এই এলাকায় ডেলিভারি ম্যান নেই</span>@endif
                                @endif
                            </td>
                            <td>
                                @if ($t['confirmed'])
                                    <x-filament::badge color="success">ঠিক করা @if ($t['by']) · {{ $t['by'] }} @endif</x-filament::badge>
                                @endif
                                @unless ($t['moving'])
                                    <x-filament::button size="sm" wire:click="assign('{{ $t['key'] }}')" :color="$t['confirmed'] ? 'gray' : 'primary'">ঠিক আছে</x-filament::button>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
