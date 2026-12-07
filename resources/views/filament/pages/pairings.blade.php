@php($c = $this->counts())
@php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
<x-filament-panels::page>
    <style>
        .dw-pt { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .dw-pt button { padding: 8px 14px; border-radius: 10px; border: 1px solid rgba(128, 128, 128, .3); font-weight: 600; }
        .dw-pt button.on { background: #1e5b3f; border-color: #1e5b3f; color: #fff; }
        .dw-pt button.warn:not(.on) { color: #b8322a; border-color: rgba(184, 50, 42, .4); }
        .dw-pt select { border-radius: 10px; border: 1px solid rgba(128, 128, 128, .3); padding: 8px 32px 8px 10px; background-color: transparent; }
    </style>
    <div class="dw-pt">
        <button type="button" wire:click="$set('tab', 'paired')" class="{{ $tab !== 'unpaired' ? 'on' : '' }}">জুটি ({{ $bn($c['pairs']) }})</button>
        <button type="button" wire:click="$set('tab', 'unpaired')" class="{{ $tab === 'unpaired' ? 'on' : '' }} {{ $c['unpaired'] ? 'warn' : '' }}">গৃহিণী নেই ({{ $bn($c['unpaired']) }})</button>
        <select wire:model.live="zone" aria-label="জোন">
            <option value="">সব জোন</option>
            @foreach (\App\Services\Admin\DashboardData::zones() as $k => $name)
                <option value="{{ $k }}">{{ $name }}</option>
            @endforeach
        </select>
    </div>
    @if ($tab !== 'unpaired')
        <p style="font-size: .85rem; opacity: .7; margin-top: -8px">গৃহিণী বা এলাকা ম্যানেজার ধরে সাজাতে টেবিলের ওপরে "গ্রুপ" বেছে নিন। "জুটি বদলান" চাপলে এখান থেকেই অন্য গৃহিণী দেওয়া যায়।</p>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
