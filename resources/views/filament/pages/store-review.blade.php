<x-filament-panels::page>
    <x-filament::section heading="এখন" description="গুগল প্লে আর অ্যাপ স্টোরের লোকেরা অ্যাপ নিজে চালিয়ে দেখেন। তাঁরা আমাদের SMS পান না, তাই একটা আলাদা নম্বর আর নির্দিষ্ট কোড দিয়ে লগইন করেন। কাজ শেষ হলে বন্ধ করে দিতে পারেন।">
        <dl style="font-size:.875rem">
            <div style="display:flex;justify-content:space-between;padding:.5rem 0"><dt>অবস্থা</dt><dd style="font-weight:600">{{ $on ? 'চালু' : 'বন্ধ' }}</dd></div>
            <div style="display:flex;justify-content:space-between;padding:.5rem 0;border-top:1px solid rgba(128,128,128,.2)"><dt>নম্বর</dt><dd style="font-weight:600">{{ $phone ?: '—' }}</dd></div>
            <div style="display:flex;justify-content:space-between;padding:.5rem 0;border-top:1px solid rgba(128,128,128,.2)"><dt>কোড</dt><dd style="font-weight:600">{{ $hasCode ? 'রাখা আছে (দেখানো হয় না)' : '—' }}</dd></div>
        </dl>
    </x-filament::section>
</x-filament-panels::page>
