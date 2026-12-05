@php($tk = fn (int $p) => '৳'.\App\Models\Order::banglaDigits((string) intdiv($p, 100)))
<x-filament-panels::page>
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
