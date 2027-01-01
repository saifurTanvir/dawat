<x-filament-panels::page>
    @php($noAnswer = \App\Services\Regular\NoAnswer::rules())
    <x-filament::section heading="না জানালে কী হবে" description="বদলাতে ওপরের “না জানালে কী হবে” চাপুন।">
        <dl style="font-size:.875rem">
            <div style="display:flex;justify-content:space-between;gap:1rem;padding:.5rem 0"><dt>গ্রাহক রাতে “নেব” না জানালে</dt><dd style="font-weight:600">{{ \App\Services\Regular\NoAnswer::CUSTOMER[$noAnswer['customer']] }}</dd></div>
            <div style="display:flex;justify-content:space-between;gap:1rem;padding:.5rem 0;border-top:1px solid rgba(128,128,128,.2)"><dt>গৃহিণী রাতে মেনু না দিলে</dt><dd style="font-weight:600">{{ \App\Services\Regular\NoAnswer::COOK[$noAnswer['cook']] }}</dd></div>
            <div style="display:flex;justify-content:space-between;gap:1rem;padding:.5rem 0;border-top:1px solid rgba(128,128,128,.2)"><dt>যে দিনের খাবার থেকে</dt><dd style="font-weight:600">{{ \App\Support\BnDate::day($noAnswer['from']) }}</dd></div>
        </dl>
    </x-filament::section>

    <x-filament::section heading="এখন যা চালু" description="গৃহিণী আর গ্রাহক অ্যাপে এই সময়গুলোই দেখেন; SMS আর বটও এগুলোই বলে। বদলাতে ওপরের “সময় বদলান” চাপুন।">
        <dl style="font-size:.875rem">
            @foreach ($rows as $row)
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:1rem;padding:.5rem 0;{{ $loop->first ? '' : 'border-top:1px solid rgba(128,128,128,.2)' }}">
                    <dt>{{ $row['label'] }}</dt>
                    <dd style="flex-shrink:0;text-align:end;font-weight:600">
                        {{ $row['value'] }}
                        @if ($row['changed'])
                            <span style="display:block;font-size:.75rem;font-weight:400;color:#b45309">বদলানো</span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="কোনটা কোথায় লাগে" collapsible collapsed>
        <ul style="list-style:disc;padding-inline-start:1.25rem;font-size:.875rem;line-height:1.8">
            <li>গৃহিণীর অ্যাপের “আজকের কাজ”: কালকের হ্যাঁ/না, “আজ কী রান্না করবেন”, “খাবার তৈরি”।</li>
            <li>রিমাইন্ডার আর নিজে থেকে পোস্ট ঠিক এই সময়ে চলে (প্রতি মিনিটে দেখা হয়)।</li>
            <li>ফিডের অর্ডারের SMS-এ “এত মিনিটের মধ্যে জানান” লেখা।</li>
            <li>গ্রাহকের “আজকের খাবার” আর সেটিংস পাতা: সময় পেরোলে বোতাম বন্ধ, লেখা আসে “এলাকা ম্যানেজারকে ফোন করুন”।</li>
        </ul>
    </x-filament::section>

    <x-filament::section heading="বটের জ্ঞানে সময় লিখতে" description="বটের জ্ঞানের লেখায় নিচের শব্দ দিলে বট সবসময় এখনকার সময়টা বলে — সময় বদলালে লেখা বদলাতে হয় না।" collapsible collapsed>
        <dl style="font-size:.875rem">
            @foreach ($rows as $row)
                <div style="padding:.5rem 0">
                    <dt style="opacity:.7">{{ $row['label'] }}</dt>
                    <dd><code class="text-xs">{{ $row['token'] }}</code></dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>
</x-filament-panels::page>
