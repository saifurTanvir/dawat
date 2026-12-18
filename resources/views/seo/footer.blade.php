{{-- F31: links that let search engines (and people) reach every public page. --}}
<footer class="mt-14 border-t border-rule pt-6 pb-10 text-sm text-muted">
    <p class="font-semibold text-ink">যেসব এলাকায় দাওয়াত চালু আছে</p>
    {{-- Owner, 8 Dec: said once — the list of live areas, then what to do if yours is not on it. --}}
    @php([$serving, $soon] = collect($areas)->partition(fn ($a) => $a->for_customers))
    @if ($serving->isNotEmpty())
        <ul class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
            @foreach ($serving as $a)
                <li><a href="{{ url('/area/'.$a->slug) }}" class="font-semibold text-leaf underline-offset-2 hover:underline">{{ $a->name }}</a></li>
            @endforeach
        </ul>
    @endif
    <p class="mt-2">{{ \App\Models\Area::LAUNCH_TAIL }}</p>
    <details class="mt-3">
        <summary class="cursor-pointer">শিগগিরই চালু হবে যেসব এলাকায়</summary>
        <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
            @foreach ($soon as $a)
                <li><a href="{{ url('/area/'.$a->slug) }}" class="text-leaf underline-offset-2 hover:underline">{{ $a->name }}</a></li>
            @endforeach
        </ul>
    </details>
    <ul class="mt-5 flex flex-wrap gap-x-4 gap-y-1">
        <li><a href="{{ url('/') }}" class="text-leaf underline-offset-2 hover:underline">আজকের খাবার</a></li>
        <li><a href="{{ url('/lunch') }}" class="text-leaf underline-offset-2 hover:underline">প্রতিদিনের দুপুরের খাবার</a></li>
        <li><a href="{{ url('/rannaghor') }}" class="text-leaf underline-offset-2 hover:underline">রান্না করে আয় করুন</a></li>
        <li><a href="{{ url('/about') }}" class="text-leaf underline-offset-2 hover:underline">দাওয়াত সম্পর্কে</a></li>
    </ul>
    <p class="mt-5">
        যোগ দিতে বা আরও জানতে যোগাযোগ করুন: <a href="tel:{{ \App\Support\Seo::phoneIntl() }}" class="font-semibold text-ink">{{ \App\Support\Seo::phoneBangla() }}</a>
        · <a href="{{ \App\Support\Contact::whatsappUrl() }}" class="text-leaf underline-offset-2 hover:underline" rel="noopener">হোয়াটসঅ্যাপ</a>
        · <a href="mailto:{{ \App\Support\Seo::email() }}" class="text-leaf underline-offset-2 hover:underline">{{ \App\Support\Seo::email() }}</a>
        @if (\App\Support\Contact::facebookGroup())
            · <a href="{{ \App\Support\Contact::facebookGroup() }}" class="text-leaf underline-offset-2 hover:underline" rel="noopener">ফেসবুক গ্রুপ</a>
        @endif
        @if (\App\Support\Contact::facebookPage())
            · <a href="{{ \App\Support\Contact::facebookPage() }}" class="text-leaf underline-offset-2 hover:underline" rel="noopener">ফেসবুক পেজ</a>
        @endif
    </p>
    <p class="mt-1">Dawat — homemade food in Dhaka.</p>
</footer>
