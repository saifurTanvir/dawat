<x-filament-panels::page>
    <x-filament::section heading="এখন যা দেখানো হয়" description="ওয়েবসাইটের নিচে, অ্যাপের নিচে, 'দাওয়াত সম্পর্কে' পাতায়, গোপনীয়তা নীতিতে, লগইনে কোড না এলে হোয়াটসঅ্যাপে আর বটের উত্তরে এগুলোই যায়। বদলাতে ওপরের “বদলান” চাপুন।">
        <dl style="font-size:.875rem">
            @foreach ($rows as $row)
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:1rem;padding:.5rem 0;{{ $loop->first ? '' : 'border-top:1px solid rgba(128,128,128,.2)' }}">
                    <dt>{{ $row['label'] }}</dt>
                    <dd style="text-align:end;font-weight:600;word-break:break-all">{{ $row['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>
    <x-filament::section heading="বটের জ্ঞানে লিখতে" collapsible collapsed>
        <p style="font-size:.875rem;line-height:1.8">বটের জ্ঞানের লেখায় <code>@{{contact_phone}}</code>, <code>@{{contact_whatsapp}}</code>, <code>@{{contact_email}}</code> লিখলে বট সবসময় এখনকার নম্বর আর ইমেইল বলে — বদলালে বটের লেখা বদলাতে হয় না।</p>
    </x-filament::section>
</x-filament-panels::page>
