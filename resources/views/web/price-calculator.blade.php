{{-- Owner (24 Dec): the price calculator for customers — App\Http\Controllers\Web\PriceCalculatorController. --}}
@php
    $tk = fn ($paisa) => '৳'.\App\Models\Order::banglaDigits(number_format(round($paisa / 100)));
    $bn = fn ($n) => \App\Models\Order::banglaDigits($n);
@endphp
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1E5B3F">
    @include('partials.meta')
    <link rel="icon" type="image/png" href="/icons/favicon-48.png">
    @vite(['resources/css/app.css'])
    <style>
        body { background: #FBF8F1; color: #1f2a24; }
        .dish { display: flex; align-items: center; gap: .6rem; padding: .55rem .75rem; border-radius: .6rem; border: 1px solid #e7e1d4; background: white; cursor: pointer; }
        .dish:has(input:checked) { border-color: #1E5B3F; background: #eef6f1; }
        .dish input { accent-color: #1E5B3F; width: 1.1rem; height: 1.1rem; flex: none; }
        .bill td { padding: .45rem 0; vertical-align: top; }
        .bill td.n { text-align: right; white-space: nowrap; padding-left: 1rem; }
        .bill tr.sub td { color: #6b7280; font-size: .875rem; padding: .15rem 0 .15rem .75rem; }
        .bill tr.sum td { border-top: 1px solid #e7e1d4; font-weight: 600; }
        .bill tr.total td { border-top: 2px solid #1E5B3F; font-weight: 700; font-size: 1.25rem; padding-top: .7rem; }
        .busy #result { opacity: .55; transition: opacity .1s; }
    </style>
</head>
<body>
<main class="mx-auto max-w-5xl px-4 pt-5 pb-28">
    <a href="/" class="flex items-center gap-2">
        <img src="/brand/mark.png" alt="" width="63" height="32" class="h-8 w-auto">
        <img src="/brand/wordmark.png" alt="দাওয়াত" width="100" height="32" class="h-8 w-auto">
    </a>

    <h1 class="mt-6 font-serif text-3xl font-bold">খাবারের দাম কত হবে?</h1>
    <p class="mt-2 text-gray-600">প্লেটে কী কী থাকবে বেছে নিন। আজকের বাজারদর ধরে দাম কীভাবে হয় — রান্নার খরচ, গৃহিণীর পরিশ্রম, বক্স আর ডেলিভারি — নিচে ভেঙে দেখানো হবে।</p>

    <form id="calc" method="get" action="/calculator" class="mt-6 grid gap-8 lg:grid-cols-[minmax(0,1fr)_minmax(0,24rem)] lg:items-start">
        <div class="space-y-6">
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block">
                    <span class="text-sm font-semibold">আপনার এলাকা</span>
                    <select name="area" class="mt-1 w-full rounded-lg border border-[#e7e1d4] bg-white px-3 py-2">
                        <option value="">এলাকা বাছুন</option>
                        @foreach ($areas as $a)
                            <option value="{{ $a->id }}" @selected($area?->id === $a->id)>{{ $a->name }}</option>
                        @endforeach
                    </select>
                </label>
                @if (count($catalog['oils']) > 1)
                    <label class="block">
                        <span class="text-sm font-semibold">রান্নার তেল</span>
                        <select name="oil" class="mt-1 w-full rounded-lg border border-[#e7e1d4] bg-white px-3 py-2">
                            @foreach ($catalog['oils'] as $o)
                                <option value="{{ $o['id'] }}" @selected($oilId === $o['id'])>{{ $o['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>

            @foreach ($catalog['sections'] as $section)
                <fieldset>
                    <legend class="text-lg font-semibold">{{ $section['label'] }}</legend>
                    @foreach ($section['groups'] as $group)
                        @if ($group['name'])
                            <p class="mt-3 text-sm font-semibold text-gray-500">{{ $group['name'] }}</p>
                        @endif
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($group['dishes'] as $dish)
                                <label class="dish">
                                    <input type="checkbox" name="d[]" value="{{ $dish['id'] }}" @checked(in_array($dish['id'], $picked, true))>
                                    <span>{{ $dish['name'] }}</span>
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                </fieldset>
            @endforeach
            <noscript><button class="rounded-lg bg-[#1E5B3F] px-5 py-2.5 font-semibold text-white">দাম দেখুন</button></noscript>
        </div>

        <section id="result" class="rounded-2xl border border-[#e7e1d4] bg-white p-5 lg:sticky lg:top-5">
            <h2 class="text-xl font-semibold">দামের হিসাব</h2>
            @if (! $bill)
                <p class="mt-3 text-gray-600">প্লেটে অন্তত একটা খাবার বাছুন।</p>
            @else
                <table class="bill mt-3 w-full">
                    <tbody>
                        <tr><td colspan="2" class="font-semibold">১. রান্নার খরচ (বাজারদরে)</td></tr>
                        @foreach ($quote['lines'] as $line)
                            <tr class="sub"><td>{{ $line['name'] }}</td><td class="n">{{ $tk($line['cost_paisa']) }}</td></tr>
                        @endforeach
                        <tr class="sub"><td>গ্যাস</td><td class="n">{{ $tk($quote['gas_paisa']) }}</td></tr>
                        <tr><td>মোট রান্নার খরচ</td><td class="n">{{ $tk($bill['cost']) }}</td></tr>
                        <tr><td>২. গৃহিণীর পরিশ্রম ও দাওয়াতের সেবা</td><td class="n">+ {{ $tk($bill['work']) }}</td></tr>
                        <tr class="sum"><td>খাবারের দাম</td><td class="n">{{ $tk($bill['food']) }}</td></tr>
                        @if ($bill['box'] > 0)
                            <tr><td>৩. খাবারের বক্স<div class="text-sm text-gray-500">{{ $tk($bill['box_full']) }}-এর বক্স, আপনি দেন {{ $bn($bill['box_pct']) }}% — বাকিটা গৃহিণী</div></td><td class="n">+ {{ $tk($bill['box']) }}</td></tr>
                        @endif
                        <tr><td>{{ $bill['box'] > 0 ? '৪' : '৩' }}. ডেলিভারি চার্জ<div class="text-sm text-gray-500">{{ $area ? $area->name : 'এলাকা বাছলে আপনার এলাকার চার্জ দেখাবে' }}</div></td><td class="n">+ {{ $tk($bill['delivery']) }}</td></tr>
                        <tr class="total"><td>আপনি দেবেন</td><td class="n">{{ $tk($bill['total']) }}</td></tr>
                    </tbody>
                </table>
                <p class="mt-4 text-sm text-gray-500">এটা আনুমানিক দাম। প্রতিটা গৃহিণী নিজের দাম ঠিক করেন, তাই আসল দাম একটু কম-বেশি হতে পারে; বাজারদর বদলালে এই হিসাবও বদলায়।</p>
            @endif
            <a href="/" class="mt-4 block rounded-lg bg-[#1E5B3F] px-5 py-2.5 text-center font-semibold text-white">দাওয়াতে খাবার নিন</a>
        </section>
    </form>
</main>

<div id="bar" class="fixed inset-x-0 bottom-0 border-t border-[#e7e1d4] bg-white/95 px-4 py-3 lg:hidden" @if (! $bill) hidden @endif>
    <a href="#result" class="mx-auto flex max-w-5xl items-center justify-between">
        <span class="text-gray-600">আপনি দেবেন</span>
        <span id="bar-total" class="text-xl font-bold">{{ $bill ? $tk($bill['total']) : '' }}</span>
        <span class="text-sm font-semibold text-[#1E5B3F]">হিসাব দেখুন ↓</span>
    </a>
</div>

<script>
    // Ticking a dish updates only the bill (the same page fetched again), keeping where you are.
    (() => {
        const form = document.getElementById('calc');
        let timer, n = 0;
        const update = () => {
            const url = '/calculator?' + new URLSearchParams([...new FormData(form), ['d[]', '0']]).toString();
            const mine = ++n;
            document.body.classList.add('busy');
            fetch(url, { headers: { Accept: 'text/html' } }).then(r => r.text()).then(html => {
                if (mine !== n) return;
                const doc = new DOMParser().parseFromString(html, 'text/html');
                document.getElementById('result').innerHTML = doc.getElementById('result').innerHTML;
                const bar = doc.getElementById('bar');
                document.getElementById('bar').hidden = bar.hidden;
                document.getElementById('bar-total').textContent = doc.getElementById('bar-total').textContent;
                history.replaceState(null, '', url);
            }).finally(() => { if (mine === n) document.body.classList.remove('busy'); });
        };
        form.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(update, 150); });
    })();
</script>
</body>
</html>
