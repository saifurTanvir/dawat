<x-filament-panels::page>
    @php($t = $this->ticket())
    @if (! $t)
        <x-filament::section>
            <p>এই নম্বরের কোনো টিকিট নেই, অথবা এটা আপনার দেখার অনুমতি নেই।</p>
        </x-filament::section>
    @else
        @php($now = $this->now())
        <x-filament::section>
            <div style="display:grid;gap:.4rem;font-size:.9rem">
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
                    <x-filament::badge :color="$now->status->getColor()">{{ $now->status->label() }}</x-filament::badge>
                    <span style="font-weight:600">{{ $t->key() }}</span>
                </div>
                @if ($t->details)
                    <p style="white-space:pre-line">{{ $t->details }}</p>
                @endif
                <p style="color:rgb(107 114 128)">
                    কার কাজ: {{ $now->user?->name ?: $now->user?->phone }}
                    @if ($t->assigner) · দিয়েছেন: {{ $t->assigner->name ?: $t->assigner->phone }} @endif
                    · প্রথম দিন {{ \App\Support\BnDate::day($t->day) }}@if (count($this->days()) > 1) · {{ $this->daysCount() }} দিন ধরে @endif
                </p>
                @if ($line = \App\Filament\Support\StaffTaskColumns::timesLine($now))
                    <p>{!! $line !!}</p>
                @endif
                @if (count($this->days()) > 1)
                    <details><summary style="cursor:pointer;color:rgb(107 114 128)">দিনে দিনে</summary>
                        <ul style="margin-top:.3rem">@foreach ($this->days() as $d)<li>{{ $d['when'] }} — {{ $d['text'] }}</li>@endforeach</ul>
                    </details>
                @endif
            </div>
        </x-filament::section>

        <x-filament::section heading="কমেন্ট">
            <div style="display:grid;gap:.7rem">
                @forelse ($t->comments()->with('user')->get() as $c)
                    <div style="border-radius:.6rem;border:1px solid rgb(229 231 235 / .6);padding:.55rem .8rem">
                        <div style="font-size:.8rem;color:rgb(107 114 128)">{{ $c->user?->name ?: $c->user?->phone ?: '—' }} · {{ \App\Support\BnDate::dayTime($c->created_at) }}</div>
                        <div style="white-space:pre-line;margin-top:.15rem">{{ $c->body }}</div>
                    </div>
                @empty
                    <p style="color:rgb(107 114 128);font-size:.9rem">এখনো কোনো কমেন্ট নেই।</p>
                @endforelse

                <form wire:submit="addComment" style="display:grid;gap:.5rem">
                    <textarea wire:model="body" rows="3" placeholder="কিছু জিজ্ঞেস করুন বা জানান…" style="width:100%;border-radius:.5rem;border:1px solid rgb(209 213 219);padding:.55rem;background:transparent;font-family:inherit"></textarea>
                    @error('body')<p style="color:rgb(220 38 38);font-size:.85rem">{{ $message }}</p>@enderror
                    <div><x-filament::button type="submit" icon="heroicon-o-chat-bubble-left">কমেন্ট দিন</x-filament::button></div>
                </form>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
