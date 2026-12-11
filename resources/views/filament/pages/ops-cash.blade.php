<x-filament-panels::page>
    @php($tk = fn (int $p) => \App\Support\BnDate::taka($p))
    <style>.dawat-cash td, .dawat-cash th { padding: 8px 12px 8px 0; text-align: left; vertical-align: middle; } .dawat-cash .r { text-align: right; } .dawat-cash .muted { color: rgb(107 114 128); font-size: .8rem; display: block; }</style>

    <x-filament::section heading="রাইডার টাকা দিয়েছেন — বুঝে নিন" description="গুনে মিলিয়ে “বুঝে পেয়েছি” চাপুন। না মিললে “পাইনি” — টাকা তখন রাইডারের হাতেই ধরা থাকবে।">
        @if ($waiting->isEmpty())
            <p class="text-sm text-gray-500">এখন বুঝে নেওয়ার মতো কিছু নেই।</p>
        @else
            <table class="dawat-cash w-full text-sm">
                <tbody>
                    @foreach ($waiting as $h)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2 font-medium">{{ $h->from?->name }} <span class="muted">{{ $h->from?->phone }} · {{ \App\Models\Order::banglaDigits($h->orders_count) }}টা বক্স · {{ $h->created_at->timezone('Asia/Dhaka')->format('H:i') }}@if (auth()->user()->isAdmin()) · {{ $h->to?->name }}-কে @endif</span></td>
                            <td class="r" style="font-weight:700">{{ $tk($h->amount_paisa) }}</td>
                            <td class="r">{{ ($this->gotAction)(['id' => $h->id]) }} {{ ($this->notGotAction)(['id' => $h->id]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="অপারেশন হেডের হাতে" description="রাইডারদের কাছ থেকে বুঝে নেওয়া টাকা — দাওয়াতকে দিন; অ্যাডমিন “টাকা বুঝে পেয়েছি” চাপলে শূন্য হবে।">
        <table class="dawat-cash w-full text-sm">
            <tbody>
                @foreach ($heads as $row)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-2 font-medium">{{ $row['user']->name }}
                            @if ($row['said'])<span class="muted" style="color:#b45309">দাওয়াতকে {{ $tk($row['said']) }} দিয়েছেন বলেছেন — অ্যাডমিনের বুঝে নেওয়া বাকি</span>@endif
                        </td>
                        <td class="r" style="font-weight:700">{{ $tk($row['held']) }}</td>
                        <td class="r">@if ($isHead && $row['user']->id === auth()->id() && $row['held'] > 0 && ! $row['said']){{ $this->giveDawatAction }}@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="রাইডারদের হাতে এখনো" description="গ্রাহকের কাছ থেকে তুলেছেন, এখনো অপারেশন হেড বুঝে নেননি।">
        @if ($riders->isEmpty())
            <p class="text-sm text-gray-500">কারো হাতে টাকা নেই।</p>
        @else
            <table class="dawat-cash w-full text-sm">
                <tbody>
                    @foreach ($riders as $row)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2">{{ $row['user']->name }} <span class="muted">{{ $row['user']->phone }}</span></td>
                            <td class="r" style="font-weight:600">{{ $tk($row['held']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="সাম্প্রতিক হাত বদল" collapsible collapsed>
        <table class="dawat-cash w-full text-sm">
            <tbody>
                @foreach ($recent as $h)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-2">{{ $h->from?->name }} → {{ $h->to?->name ?? 'দাওয়াত' }} <span class="muted">{{ $h->created_at->timezone('Asia/Dhaka')->format('d M, H:i') }} · {{ $h->confirmed_at ? 'বুঝে নিয়েছেন ('.$h->confirmer?->name.')' : ($h->rejected_at ? 'পাননি'.($h->reject_note ? ': '.$h->reject_note : '') : 'বুঝে নেওয়া বাকি') }}@if ($h->note) · {{ $h->note }}@endif</span></td>
                        <td class="r">{{ $tk($h->amount_paisa) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
