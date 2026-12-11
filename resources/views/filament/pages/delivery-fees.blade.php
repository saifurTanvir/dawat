@php($tk = fn (int $p) => '৳'.\App\Models\Order::banglaDigits((string) intdiv($p, 100)))
<x-filament-panels::page>
    {{-- F179 --}}
    <x-filament::section heading="অফিসের ট্রিপের ভাড়া" description="অফিসের গ্রাহকদের ডেলিভারি চার্জ এই নিয়মে: এক ট্রিপের ভাড়া ÷ ট্রিপের প্লেট। দূরত্ব আমাদের নিজের রাস্তার ম্যাপে পিন থেকে পিন সবচেয়ে ছোট রাস্তা — রাইডার ঘুরে গেলেও বেশি ধরা হয় না; রাইডারের ক্রম আর সবচেয়ে ভালো ক্রমের যেটা ছোট সেটা। গ্রাহক আগে আনুমানিক দাম দেখেন (প্রথম অংশ পুরোটা ধরে), অফিসে বক্স দেওয়ার সময় আসল দাম বসে। ওপরের “ট্রিপের ভাড়া” বোতামে বদলান।">
        <p class="text-base font-semibold">{{ $tripFare }}</p>
        @if ($trips->isNotEmpty())
            <table class="mt-3 w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">কবে</th><th>অফিস</th><th>রাইডার</th><th>হিসাব</th></tr></thead>
                <tbody>
                    @foreach ($trips as $t)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2">{{ \App\Support\BnDate::dayTime($t->created_at) }}</td>
                            <td>{{ $t->drop?->company?->name }}{{ $t->drop && $t->drop->trip > 1 ? ' · ট্রিপ '.\App\Models\Order::banglaDigits((string) $t->drop->trip) : '' }}</td>
                            <td>{{ $t->shahidar?->name }}</td>
                            <td class="text-gray-600 dark:text-gray-300">{{ \App\Services\Delivery\OfficeTrips::describe($t) }}{{ ($t->detail['unpinned'] ?? 0) ? ' · পিন নেই '.\App\Models\Order::banglaDigits((string) $t->detail['unpinned']).' জনের' : '' }}{{ ($t->detail['office_pin'] ?? true) ? '' : ' · অফিসের পিন নেই' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @if ($receiverDues->isNotEmpty())
        {{-- F182 --}}
        <x-filament::section heading="অফিসের রিসিভারকে দাওয়াতের দেনা" description="অফিস “অফিসের কেউ নেবেন — দাওয়াত তাঁকে টাকা দেবে” হলে প্রতি ট্রিপে যা জমেছে। দেওয়ার পর “দিয়েছি” চাপুন।">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">অফিস</th><th>রিসিভার</th><th>ট্রিপ</th><th>টাকা</th><th></th></tr></thead>
                <tbody>
                    @foreach ($receiverDues as $d)
                        <tr class="border-t border-gray-200 dark:border-white/10">
                            <td class="py-2">{{ $d->name }}</td>
                            <td>{{ $d->receiver_name ?: '—' }} {{ $d->receiver_phone }}</td>
                            <td>{{ \App\Models\Order::banglaDigits((string) $d->trips) }}</td>
                            <td class="font-semibold">৳{{ \App\Models\Order::banglaDigits((string) intdiv((int) $d->amount, 100)) }}</td>
                            <td><x-filament::button size="xs" wire:click="receiverPaid({{ $d->company_id }})">দিয়েছি</x-filament::button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <x-filament::section heading="সবার জন্য" description="গ্রাহক এক প্লেটের জন্য দেখেন: গৃহিণীর দাম + ডেলিভারি চার্জ, একটাই দাম। যেখানে জোন বা এলাকার আলাদা চার্জ নেই, সেখানে এটা।">
        <p class="text-2xl font-semibold">{{ $tk($global) }} <span class="text-sm font-normal text-gray-500">প্রতি প্লেট</span></p>
    </x-filament::section>

    <x-filament::section heading="জোন ধরে" description="জোনের চার্জ থাকলে সেই জোনের এলাকাগুলোতে সেটা লাগে। একটা এলাকা দুই জোনে থাকলে তালিকায় আগের জোনেরটা।">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500"><th class="py-2">জোন</th><th>চার্জ</th><th>এলাকা</th></tr></thead>
            <tbody>
                @foreach ($zones as $z)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-2 font-medium">{{ $z['name'] }}</td>
                        <td>{{ $z['fee'] === null ? 'সবার চার্জ' : $tk($z['fee']) }}</td>
                        <td class="text-gray-500">{{ $z['areas'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="এলাকার নিজের চার্জ" description="এটাই সবার আগে লাগে। এলাকা পাতায় এলাকা এডিট করে বসান বা খালি করুন।">
        @if ($areas->isEmpty())
            <p class="text-sm text-gray-500">কোনো এলাকার আলাদা চার্জ নেই।</p>
        @else
            <table class="w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-2">এলাকা</th><th>চার্জ</th></tr></thead>
                <tbody>
                    @foreach ($areas as $a)
                        <tr class="border-t border-gray-200 dark:border-white/10"><td class="py-2 font-medium">{{ $a->name }}</td><td>{{ $tk($a->delivery_fee_paisa) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        <p class="mt-3 text-sm"><a href="{{ $areasUrl }}" class="text-primary-600 hover:underline">এলাকা পাতায় যান</a></p>
    </x-filament::section>
    <x-filament::section heading="এলাকা ম্যানেজারের আয়" description="প্রতিটা বক্স পৌঁছে দিলে এলাকা ম্যানেজার যা পান। ওপরের “এলাকা ম্যানেজারের আয়” বোতামে বদলান; দেওয়া হয় টাকার হিসাব পাতা থেকে।">
        <p class="text-lg font-semibold">{{ $amPay }}</p>
    </x-filament::section>
</x-filament-panels::page>
