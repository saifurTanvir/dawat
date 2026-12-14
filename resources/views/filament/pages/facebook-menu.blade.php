<x-filament-panels::page>
    <x-filament::section>
        <p style="font-size:.875rem;line-height:1.7">
            @if ($settings['enabled'])
                প্রতিদিন {{ $lunchAt }} দুপুরের আর {{ $dinnerAt }} রাতের পোস্ট নিজে থেকে তৈরি হয় — সেই বেলার পোস্ট হওয়া খাবার, দাম, লিংক আর ফোন নম্বর দিয়ে; শুরুর কথাটা লেখে AI।
                {{ $settings['auto_publish'] ? 'তৈরি হয়েই পেজে চলে যায়।' : 'তৈরি হলে নোটিফিকেশন যায়; এখানে দেখে "ফেসবুকে পাঠান" চাপুন।' }}
            @else
                নিজে থেকে তৈরি বন্ধ আছে। ওপরের বোতাম দিয়ে নিজে বানাতে পারেন, বা "সময় ও নিয়ম" থেকে চালু করুন।
            @endif
        </p>
    </x-filament::section>

    @forelse ($today as $post)
        <x-filament::section :heading="'আজ '.$post->meal_slot->label().' — '.$post->statusLabel()" :description="count($post->dishes).'টা খাবার'.($post->ai_written ? ' · শুরুর কথা AI-এর লেখা' : '')">
            <div style="white-space:pre-wrap;font-size:.9rem;line-height:1.7;padding:.75rem;border:1px solid rgba(128,128,128,.25);border-radius:.5rem">{{ $post->caption }}</div>
            @if ($post->error)
                <p style="margin-top:.5rem;font-size:.85rem;color:#b91c1c">{{ $post->error }}</p>
            @endif
            <div style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem">
                @if ($post->status === 'posted')
                    <span style="font-size:.85rem">পেজে গেছে {{ $post->posted_at?->timezone('Asia/Dhaka')->format('g:i a') }}{{ $post->postedBy ? ' · '.$post->postedBy->name : '' }}</span>
                    @if ($post->fbUrl())
                        <a href="{{ $post->fbUrl() }}" target="_blank" rel="noopener" style="font-size:.85rem;text-decoration:underline">ফেসবুকে দেখুন</a>
                    @endif
                @else
                    {{ ($this->publishAction)(['post' => $post->id]) }}
                    {{ ($this->editAction)(['post' => $post->id]) }}
                    {{ ($this->rewriteAction)(['post' => $post->id]) }}
                    @if ($post->status !== 'skipped')
                        {{ ($this->skipAction)(['post' => $post->id]) }}
                    @endif
                @endif
            </div>
        </x-filament::section>
    @empty
        <x-filament::section>
            <p style="font-size:.875rem">আজকের পোস্ট এখনো তৈরি হয়নি। ওপরের "দুপুরের পোস্ট বানান" বা "রাতের পোস্ট বানান" চাপুন — সেই বেলার খাবার পোস্ট হয়ে থাকলে তৈরি হবে।</p>
        </x-filament::section>
    @endforelse

    @if ($recent->isNotEmpty())
        <x-filament::section heading="আগের দিনগুলো" collapsible collapsed>
            <ul style="font-size:.85rem;line-height:1.9">
                @foreach ($recent as $post)
                    <li>{{ $post->service_date->format('j M') }} · {{ $post->meal_slot->label() }} · {{ $post->statusLabel() }}{{ $post->postedBy ? ' · '.$post->postedBy->name : '' }}
                        @if ($post->fbUrl()) · <a href="{{ $post->fbUrl() }}" target="_blank" rel="noopener" style="text-decoration:underline">দেখুন</a>@endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
