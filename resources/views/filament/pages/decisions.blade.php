<x-filament-panels::page>
    <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
        <x-filament::input type="search" wire:model.live.debounce.400ms="q" placeholder="খুঁজুন — যেমন: দাম, বাড্ডা, প্যাকেজিং" />
    </x-filament::input.wrapper>
    @php($rows = $this->decisions())
    @if ($rows->isEmpty())
        <p style="color:rgb(107 114 128)">{{ $q !== '' ? 'এই কথায় কোনো সিদ্ধান্ত পাওয়া যায়নি।' : 'এখনো কোনো মিটিংয়ে সিদ্ধান্ত লেখা হয়নি।' }}</p>
    @else
        <ul style="display:grid;gap:.6rem">
            @foreach ($rows as $r)
                <li style="border-radius:.75rem;border:1px solid rgb(229 231 235);padding:.7rem 1rem">
                    <div style="font-weight:500">{{ $r['text'] }}</div>
                    <a href="{{ $r['url'] }}" style="font-size:.8rem;color:rgb(107 114 128)">{{ \App\Support\BnDate::day($r['meeting']->starts_at) }} · {{ $r['meeting']->title }}</a>
                </li>
            @endforeach
        </ul>
    @endif
</x-filament-panels::page>
