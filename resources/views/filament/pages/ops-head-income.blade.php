@php($t = fn (int $p) => \App\Support\BnDate::taka($p))
<x-filament-panels::page>
    <style>.dawat-oh td, .dawat-oh th { padding: 6px 12px 6px 0; text-align: left; } .dawat-oh .r { text-align: right; } .dawat-oh .muted { color: rgb(107 114 128); }</style>
    <p class="text-sm text-gray-500">নিয়ম: {{ $rule }}। যে ট্রিপে রাইডার আপনি ঠিক করেছেন, তার প্রতিটা সফল ডেলিভারিতে আয় হয়। বাতিল বা ব্যর্থ বক্সে হয় না।</p>

    @forelse ($rows as $row)
        <x-filament::section :heading="$row['user']->name ?: $row['user']->phone">
            @if ($admin)<div class="mb-2">{{ ($this->payAction)(['head' => $row['user']->id]) }}</div>@endif
            <table class="dawat-oh w-full text-sm">
                <tbody>
                    <tr><td>আজ</td><td class="r">{{ $t($row['today_paisa']) }}</td></tr>
                    <tr><td>গত ৭ দিন</td><td class="r">{{ $t($row['week_paisa']) }}</td></tr>
                    <tr><td>এই মাস</td><td class="r">{{ $t($row['month_paisa']) }}</td></tr>
                    <tr><td style="font-weight:600">পাওনা (এখনো দেওয়া হয়নি)</td><td class="r" style="font-weight:700">{{ $t($row['due_paisa']) }}</td></tr>
                    <tr><td class="muted">আগে দেওয়া হয়েছে</td><td class="r muted">{{ $t($row['paid_paisa']) }}</td></tr>
                </tbody>
            </table>
            @foreach ($row['days'] as $d)
                <details class="mt-2 text-sm">
                    <summary class="cursor-pointer">{{ $d['label'] }} — {{ $t($d['total_paisa']) }}</summary>
                    <table class="dawat-oh w-full mt-1">
                        <tbody>
                            @foreach ($d['rows'] as $r)
                                <tr><td>{{ $r['what'] }}</td><td class="muted">{{ $r['meal'] }}</td><td class="r muted">চার্জ {{ $t($r['delivery_paisa']) }}</td><td class="r">{{ $t($r['amount_paisa']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </details>
            @endforeach
        </x-filament::section>
    @empty
        <x-filament::section><p class="text-sm text-gray-500">এখনো কোনো অপারেশন হেড নেই।</p></x-filament::section>
    @endforelse
</x-filament-panels::page>
