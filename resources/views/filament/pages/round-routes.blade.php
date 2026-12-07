<x-filament-panels::page>
    @php($bn = fn ($n) => \App\Models\Order::banglaDigits((string) $n))
    @php($min = fn (?int $s) => $s === null ? '—' : $bn(round($s / 60, 1)).' মি')
    <style>
        .rr-cards { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); }
        .rr-card { border: 1px solid rgb(229 231 235); border-radius: .75rem; padding: .75rem 1rem; }
        .dark .rr-card { border-color: rgba(255,255,255,.1); }
        .rr-card b { display: block; font-size: 1.35rem; margin-top: .15rem; }
        .rr-muted { font-size: .8rem; color: rgb(107 114 128); }
        .rr-ok { color: #16a34a; } .rr-bad { color: #dc2626; }
        table.rr { width: 100%; font-size: .85rem; }
        table.rr th, table.rr td { padding: 6px 8px 6px 0; text-align: left; border-top: 1px solid rgba(156,163,175,.25); }
        table.rr td.r, table.rr th.r { text-align: right; }
    </style>

    <div class="rr-cards">
        <div class="rr-card">
            <span class="rr-muted">রাস্তার হিসাব (OSRM)</span>
            @if ($router !== 'osrm')
                <b>বন্ধ</b><span class="rr-muted">সোজা দূরত্ব দিয়ে চলছে (ROUND_ROUTER=straight)</span>
            @elseif ($status === 'up')
                <b class="rr-ok">চালু</b><span class="rr-muted">উত্তর দিল {{ $bn($ms) }} মিলিসেকেন্ডে</span>
            @else
                <b class="rr-bad">পাওয়া যাচ্ছে না</b><span class="rr-muted">এখন সোজা দূরত্ব দিয়ে চলছে। সার্ভারে OSRM বসানো আর ম্যাপ পাঠানো হয়েছে কিনা দেখুন।</span>
            @endif
        </div>
        <div class="rr-card">
            <span class="rr-muted">গত ৩০ দিনে মাপা পথ</span>
            <b>{{ $bn($summary['legs']) }}টা</b>
            <span class="rr-muted">যে বাসায় গৃহিণী "আরও সময় লাগবে" বলেছেন, সেগুলো বাদ</span>
        </div>
        <div class="rr-card">
            <span class="rr-muted">রাস্তা ধরে হিসাব কতটা মেলে</span>
            @if ($summary['road'])
                <b>আসল সময় = হিসাবের {{ $bn($summary['road']['ratio']) }} গুণ</b>
                <span class="rr-muted">{{ $bn($summary['road']['n']) }}টা পথ থেকে (মাঝের মান)। ১ মানে একদম মেলে।</span>
            @else
                <b>—</b><span class="rr-muted">এখনো মাপা হয়নি</span>
            @endif
        </div>
        <div class="rr-card">
            <span class="rr-muted">সোজা দূরত্বের হিসাব কতটা মেলে</span>
            @if ($summary['straight'])
                <b>আসল সময় = হিসাবের {{ $bn($summary['straight']['ratio']) }} গুণ</b>
                <span class="rr-muted">{{ $bn($summary['straight']['n']) }}টা পথ থেকে</span>
            @else
                <b>—</b><span class="rr-muted">এখনো মাপা হয়নি</span>
            @endif
        </div>
        <div class="rr-card">
            <span class="rr-muted">সময়ের গুণক</span>
            <b>{{ $bn($factor) }}</b>
            <span class="rr-muted">
                {{ $factorSet ? 'অ্যাডমিন থেকে বসানো।' : 'এখনো বসানো হয়নি (সার্ভারের ডিফল্ট)।' }}
                @if ($summary['suggest'] && abs($summary['suggest'] - $factor) >= 0.05)
                    আসল রাউন্ড দেখে প্রস্তাব: {{ $bn($summary['suggest']) }} — ওপরে "প্রস্তাবিত গুণক বসান" চাপলেই হবে।
                @elseif ($summary['suggest'])
                    ঠিক আছে, আসল সময়ের সাথে মিলছে।
                @else
                    অন্তত ২০টা পথ মাপা হলে প্রস্তাব দেখাবে।
                @endif
            </span>
        </div>
    </div>

    <x-filament::section heading="শেষ রাউন্ডগুলোর পথ" description="প্রতিটা লাইন একটা পথ: আগের বাসা (বা যেখান থেকে রওনা) থেকে এই বাসা পর্যন্ত। আসল সময়ে বাসায় দাঁড়ানোর সময়ও ধরা আছে।">
        @if ($legs->isEmpty())
            <p class="rr-muted">এখনো কোনো রাউন্ড মাপা হয়নি। এলাকা ম্যানেজার "রওনা দিচ্ছি" চেপে রাউন্ড শুরু করলে এখানে আসবে।</p>
        @else
            <table class="rr">
                <thead><tr class="rr-muted"><th>কখন</th><th>এলাকা ম্যানেজার</th><th>কোন বাসায়</th><th class="r">সোজা দূরত্বের হিসাব</th><th class="r">রাস্তার হিসাব</th><th class="r">আসলে লাগল</th></tr></thead>
                <tbody>
                    @foreach ($legs as $l)
                        <tr>
                            <td>{{ $l->created_at->timezone('Asia/Dhaka')->locale('bn')->translatedFormat('j M, g:i A') }}</td>
                            <td>{{ $l->shahidar?->name }}</td>
                            <td>{{ $l->kitchen?->display_name }} @if ($l->kind === 'return')<span class="rr-muted">(ফেরত)</span>@endif @if ($l->from === 'start')<span class="rr-muted">· রওনার জায়গা থেকে</span>@endif @if ($l->cook_late)<span class="rr-muted">· গৃহিণী সময় চেয়েছিলেন</span>@endif</td>
                            <td class="r">{{ $min($l->straight_s) }}</td>
                            <td class="r">{{ $min($l->road_s) }} @if ($l->road_source === 'straight')<span class="rr-muted">(রাস্তার হিসাব পাওয়া যায়নি)</span>@endif</td>
                            <td class="r"><b>{{ $min($l->actual_s) }}</b></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
